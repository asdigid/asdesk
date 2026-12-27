<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AsdigServerMigrationController extends Controller
{
    private const ELIGIBLE_STATUSES = ['active', 'ssl_pending', 'suspended'];

    private const JOB_PATTERN = '/\A[a-f0-9]{32}\z/';

    public function redirectLegacy(Request $request): RedirectResponse
    {
        return redirect()->route('admin.asdig-server-migration.index', $request->query(), 301);
    }

    public function index(Request $request, ServerToolsController $worker): Response
    {
        $input = $request->validate(['job' => ['nullable', 'string', 'regex:'.self::JOB_PATTERN]]);
        $job = $input['job'] ?? null;
        $status = $job ? $worker->manageServerMigration($request, ['operation' => 'status', 'job' => $job]) : null;

        $imports = AccountOperation::query()
            ->where('action', 'backup')
            ->whereNotNull('payload->asdig_migration->source_operation_id')
            ->latest('id')
            ->simplePaginate(20)
            ->appends(array_filter(['job' => $job]));

        $accounts = HostingAccount::query()
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->orderBy('username')
            ->get(['id', 'username', 'primary_domain', 'php_version']);

        $stagedBackup = null;
        if (($status['state'] ?? null) === 'complete' && ($status['phase'] ?? null) === 'stage') {
            $stagedBackup = AccountOperation::query()
                ->where('action', 'backup')
                ->where('status', 'succeeded')
                ->where('hosting_account_id', $status['report']['destination_account_id'])
                ->where('payload->asdig_migration->sha256', $status['sha256'])
                ->where(fn ($query) => $query->whereNull('payload->backup_deletion->local_deleted')->orWhere('payload->backup_deletion->local_deleted', false))
                ->where(fn ($query) => $query->whereNull('payload->backup_deletion->pending_operation_id')->orWhere('payload->backup_deletion->pending_operation_id', 0))
                ->find($status['report']['destination_backup_id']);
        }

        return response()->view('asdig-server-migration', [
            'accounts' => $accounts,
            'imports' => $imports,
            'job' => $job,
            'status' => $status,
            'stagedBackup' => $stagedBackup,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function preflight(Request $request, ServerToolsController $worker): RedirectResponse
    {
        $input = $request->validate([
            'account' => ['required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', self::ELIGIBLE_STATUSES)],
            'archive' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,247}\.tar\.gz\z/'],
            'sha256' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'],
        ]);

        return $this->queue($request, $worker, [
            'operation' => 'preflight',
            'account' => (int) $input['account'],
            'archive' => $input['archive'],
            'sha256' => strtolower($input['sha256']),
        ]);
    }

    public function stage(Request $request, ServerToolsController $worker): RedirectResponse
    {
        $input = $request->validate([
            'preflight' => ['required', 'string', 'regex:'.self::JOB_PATTERN],
            'confirmation' => ['accepted'],
        ]);

        return $this->queue($request, $worker, ['operation' => 'stage', 'preflight' => $input['preflight']]);
    }

    /** @param array{operation: string, account?: int, archive?: string, sha256?: string, preflight?: string} $input */
    private function queue(Request $request, ServerToolsController $worker, array $input): RedirectResponse
    {
        $result = $worker->manageServerMigration($request, $input);
        if (! ($result['ok'] ?? false) || ! preg_match(self::JOB_PATTERN, $result['job'] ?? '')) {
            throw ValidationException::withMessages(['migration' => $result['message'] ?? 'The migration worker is unavailable.']);
        }

        return redirect()->route('admin.asdig-server-migration.index', ['job' => $result['job']]);
    }
}
