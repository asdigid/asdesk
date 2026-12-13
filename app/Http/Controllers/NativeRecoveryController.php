<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHostingAccountRequest;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\MailResource;
use App\WebsitePhpDefault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NativeRecoveryController extends Controller
{
    private const JOB = 'regex:/\A[a-f0-9]{32}\z/';

    public function index(Request $request, ServerToolsController $worker): Response
    {
        $input = $request->validate([
            'job' => ['nullable', 'string', self::JOB],
            'search' => ['nullable', 'string', 'max:120'],
            'availability' => ['nullable', Rule::in(['available', 'missing'])],
            'account_status' => ['nullable', Rule::in(['existing', 'absent'])],
            'per_page' => ['nullable', Rule::in([10, 25, 50])],
            'page' => ['nullable', 'integer', 'min:1'],
            'review' => ['nullable', 'integer', 'min:1'],
        ]);
        $job = $input['job'] ?? null;
        $status = $job ? $worker->manageNativeRecovery($request, ['operation' => 'status', 'job' => $job]) : null;
        $recoveryConflict = false;
        if (($status['state'] ?? null) === 'complete' && ($status['phase'] ?? null) === 'inspect') {
            $report = $status['report'] ?? [];
            $matching = HostingAccount::query()->where('username', $report['username'] ?? '')
                ->where('primary_domain', $report['primary_domain'] ?? '')
                ->where('php_version', $report['php_version'] ?? '')->first();
            if ($matching) {
                $request->session()->put('native_recovery_provision.'.$job, (int) $matching->id);
            } else {
                $recoveryConflict = HostingAccount::query()->where('username', $report['username'] ?? '')
                    ->orWhere('primary_domain', $report['primary_domain'] ?? '')->exists();
            }
        }
        $registered = null;
        if (($status['state'] ?? null) === 'complete' && ($status['phase'] ?? null) === 'register') {
            $registered = AccountOperation::query()->where('action', 'backup')->where('status', 'succeeded')
                ->where('hosting_account_id', data_get($status, 'report.destination_account_id'))
                ->where(fn ($query) => $query->whereNull('payload->backup_deletion->local_deleted')->orWhere('payload->backup_deletion->local_deleted', false))
                ->where(fn ($query) => $query->whereNull('payload->backup_deletion->pending_operation_id')->orWhere('payload->backup_deletion->pending_operation_id', 0))
                ->find(data_get($status, 'report.destination_backup_id'));
        }

        $restoreReview = null;
        $restoreOperation = null;
        $restoreReport = null;
        $pendingRestore = null;
        if (isset($input['review'])) {
            abort_unless($registered, 404);
            $restoreReview = AccountOperation::query()->where('action', 'restore_review')
                ->where('hosting_account_id', $registered->hosting_account_id)
                ->where('payload->changes->backup_id', $registered->id)->findOrFail($input['review']);
            if ($restoreReview->status === 'succeeded') {
                $restoreReport = $restoreReview->payload['restore_review'] ?? null;
                abort_unless(is_array($restoreReport) && ($restoreReport['source_backup_id'] ?? null) === $registered->id, 404);
            }
            $restoreOperation = AccountOperation::query()->where('action', 'restore_components')
                ->where('hosting_account_id', $registered->hosting_account_id)
                ->where('payload->changes->review_id', $restoreReview->id)->latest('id')->first();
            $pendingRestore = AccountOperation::query()->where('hosting_account_id', $registered->hosting_account_id)
                ->whereIn('status', ['queued', 'running'])->latest('id')->first();
        }
        $activeMailboxes = $registered ? MailResource::query()->where('hosting_account_id', $registered->hosting_account_id)
            ->where('kind', 'mailbox')->where('managed', true)->where('present', true)->where('status', 'active')->pluck('name')->all() : [];
        $listing = $this->deletedAccountListing($request);

        return response()->view('native-account-recovery', $listing + [
            'restoreReview' => $restoreReview, 'restoreReport' => $restoreReport, 'restoreOperation' => $restoreOperation,
            'pendingRestore' => $pendingRestore, 'activeMailboxes' => $activeMailboxes,
            'job' => $job, 'status' => $status, 'registered' => $registered, 'recoveryConflict' => $recoveryConflict,
            'automaticProvision' => $job ? $request->session()->get('native_recovery_provision.'.$job) : null,
            'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending', 'suspended'])
                ->orderBy('username')->get(['id', 'username', 'primary_domain', 'php_version']),
            'packages' => HostingPackage::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'phpVersions' => WebsitePhpDefault::VERSIONS,
        ])->header('Cache-Control', 'no-store, private');
    }

    private function deletedAccountListing(Request $request): array
    {
        $history = DB::table('account_operations')->where('status', 'succeeded')
            ->where(fn ($query) => $query->where('action', 'delete')->orWhere(fn ($backup) => $backup->where('action', 'backup')->whereNull('hosting_account_id')))
            ->select('account_username')->selectRaw("MAX(CASE WHEN action = 'delete' THEN created_at END) AS deleted_at, MAX(id) AS latest_operation")
            ->groupBy('account_username');
        $backups = AccountOperation::query()->where('action', 'backup')->where('status', 'succeeded')->whereNull('hosting_account_id')
            ->where(fn ($query) => $query->whereNull('payload->backup_deletion->local_deleted')->orWhere('payload->backup_deletion->local_deleted', false))
            ->where(fn ($query) => $query->whereNull('payload->backup_deletion->pending_operation_id')->orWhere('payload->backup_deletion->pending_operation_id', 0));
        $cast = DB::connection()->getDriverName() === 'sqlite' ? 'BLOB' : 'BINARY';
        $inventory = DB::query()->fromSub($history, 'history')->select('history.*')
            ->selectSub((clone $backups)->selectRaw('COUNT(*)')->whereColumn('account_operations.account_username', 'history.account_username'), 'backup_count')
            ->selectSub(DB::table('hosting_accounts')->select('status')->whereRaw("CAST(hosting_accounts.username AS {$cast}) = CAST(history.account_username AS {$cast})")->limit(1), 'current_status');
        $query = DB::query()->fromSub($inventory, 'inventory')->select('inventory.*');
        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('account_username', 'like', '%'.$search.'%');
        }
        if ($request->input('availability') === 'available') {
            $query->where('backup_count', '>', 0);
        } elseif ($request->input('availability') === 'missing') {
            $query->where('backup_count', 0);
        }
        if ($request->input('account_status') === 'existing') {
            $query->whereNotNull('current_status');
        } elseif ($request->input('account_status') === 'absent') {
            $query->whereNull('current_status');
        }
        $deletedAccounts = $query->orderByDesc('latest_operation')->paginate((int) $request->input('per_page', 10))->withQueryString();
        $retainedBackups = (clone $backups)->whereIn('account_username', $deletedAccounts->pluck('account_username'))->latest('id')
            ->get(['id', 'account_username', 'created_at'])->groupBy('account_username');

        return compact('deletedAccounts', 'retainedBackups');
    }

    public function store(Request $request, ServerToolsController $worker, string $operation): RedirectResponse
    {
        $input = match ($operation) {
            'inspect' => $request->validate(['backup' => ['required', 'integer', 'min:1', Rule::exists('account_operations', 'id')->where('action', 'backup')->where('status', 'succeeded')]]),
            'verify' => $request->validate(['restore' => ['required', 'integer', 'min:1', Rule::exists('account_operations', 'id')->where('action', 'restore_components')->where('status', 'succeeded')]]),
            'register' => $request->validate([
                'inspection' => ['required', 'string', self::JOB],
                'account' => ['required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', ['active', 'ssl_pending', 'suspended'])],
                'confirmation' => ['accepted'],
            ]),
        };
        foreach (['backup', 'account', 'restore'] as $key) {
            if (isset($input[$key])) {
                $input[$key] = (int) $input[$key];
            }
        }
        $result = $worker->manageNativeRecovery($request, ['operation' => $operation] + $input);
        if (! ($result['ok'] ?? false) || ! is_string($result['job'] ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $result['job'])) {
            throw ValidationException::withMessages(['recovery' => $result['message'] ?? 'The recovery worker is unavailable.']);
        }

        if ($operation === 'register') {
            $request->session()->forget('native_recovery_provision.'.$input['inspection']);
        }
        return redirect()->route('admin.native-recovery.index', ['job' => $result['job']]);
    }

    public function provision(StoreHostingAccountRequest $request, ServerToolsController $worker, HostingAccountController $accounts): RedirectResponse
    {
        $input = $request->validate(['inspection' => ['required', 'string', self::JOB]]);
        $result = $worker->manageNativeRecovery($request, ['operation' => 'status', 'job' => $input['inspection']]);
        $report = $result['report'] ?? [];
        if (($result['state'] ?? null) !== 'complete' || ($result['phase'] ?? null) !== 'inspect'
            || $request->validated('username') !== ($report['username'] ?? null)
            || $request->validated('primary_domain') !== ($report['primary_domain'] ?? null)
            || $request->validated('php_version') !== ($report['php_version'] ?? null)) {
            throw ValidationException::withMessages(['recovery' => 'Use the inspected backup username, domain, and PHP version for this recovery.']);
        }
        $accounts->store($request);
        if ($request->boolean('automatic_recovery')) {
            $destination = HostingAccount::query()->where('username', $request->validated('username'))->firstOrFail();
            $request->session()->put('native_recovery_provision.'.$input['inspection'], (int) $destination->id);
        }


        return redirect()->route('admin.native-recovery.index', ['job' => $input['inspection']])
            ->with('status', $request->boolean('automatic_recovery') ? 'Account provisioning queued with a generated password. This page will register the backup after provisioning completes. Reset the account password later if login access is needed.' : 'Account provisioning queued. Wait for it to finish, refresh this page, then register the backup against the new account.');
    }

    public function status(Request $request, ServerToolsController $worker, string $job): JsonResponse
    {
        $result = $worker->manageNativeRecovery($request, ['operation' => 'status', 'job' => $job]);

        $destinationId = $request->session()->get('native_recovery_provision.'.$job);
        $destination = $destinationId ? HostingAccount::query()->find($destinationId) : null;
        $ready = $destination && in_array($destination->status, ['active', 'ssl_pending', 'suspended'], true)
            && ($result['phase'] ?? null) === 'inspect' && ($result['state'] ?? null) === 'complete'
            && $destination->username === data_get($result, 'report.username')
            && $destination->primary_domain === data_get($result, 'report.primary_domain')
            && $destination->php_version === data_get($result, 'report.php_version');
        return response()->json(['state' => $result['state'] ?? 'unavailable', 'message' => $result['message'] ?? null,
            'provisioning' => (bool) $destinationId, 'provision_failed' => $destinationId && (! $destination || in_array($destination->status, ['failed', 'deleted'], true)),
            'destination_account' => $ready ? (int) $destination->id : null],
            ($result['ok'] ?? false) ? 200 : 503)->header('Cache-Control', 'no-store, private');
    }
}
