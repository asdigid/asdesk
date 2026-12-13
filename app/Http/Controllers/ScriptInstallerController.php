<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\SqlOperation;
use App\PanelFeatureSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ScriptInstallerController extends Controller
{
    private const ACTION = 'wordpress';

    public function index(Request $request): View
    {
        $admin = $request->routeIs('admin.*');
        $accounts = $this->accounts($request)
            ->where('ssl_status', 'issued')
            ->orderBy('primary_domain')
            ->get(['id', 'primary_domain']);
        $operations = $this->operations($request)->latest('id')->paginate(20);
        $canOpenReseller = $request->user()->canAccessWorkspace('reseller');

        return view($admin ? 'script-installer-admin' : 'script-installer-client', [
            'accounts' => $accounts,
            'operations' => $operations,
            'canOpenReseller' => $canOpenReseller,
            'routePrefix' => $admin ? 'admin.scripts.' : 'client.scripts.',
            'installerReady' => is_file('/usr/local/bin/wp') && is_file('/usr/local/libexec/asdesk-agent/wordpress_installer.py'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $accounts = $this->accounts($request);
        $data = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'directory' => ['required', 'string', 'regex:/\A[a-z][a-z0-9-]{0,47}\z/'],
            'title' => ['required', 'string', 'max:120', 'regex:/\A[^\x00-\x1f\x7f]+\z/u'],
            'administrator' => ['required', 'string', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{2,59}\z/'],
            'email' => ['required', 'email', 'max:254'],
        ]);
        abort_unless(is_file('/usr/local/bin/wp') && is_file('/usr/local/libexec/asdesk-agent/wordpress_installer.py'), 503, 'The WordPress installer is awaiting server setup.');

        $operation = DB::transaction(function () use ($request, $accounts, $data): AccountOperation {
            $account = $accounts->lockForUpdate()->findOrFail($data['account']);
            if ($account->ssl_status !== 'issued') {
                throw ValidationException::withMessages(['account' => 'Choose a site with an issued SSL certificate.']);
            }
            if (AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()
                || SqlOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['account' => 'An account or database operation is already pending.']);
            }

            $operation = new AccountOperation;
            $operation->hosting_account_id = $account->id;
            $operation->account_username = $account->username;
            $operation->requested_by = $request->user()->id;
            $operation->action = self::ACTION;
            $operation->status = 'queued';
            $operation->stage = 'queued';
            $operation->payload = [
                'domain' => $account->primary_domain,
                'document_root' => $account->document_root,
                'directory' => $data['directory'],
                'title' => $data['title'],
                'administrator' => $data['administrator'],
                'email' => $data['email'],
            ];
            $operation->save();
            WorkerWake::afterCommit('accounts');

            return $operation;
        }, 3);

        return to_route($request->routeIs('admin.*') ? 'admin.scripts.index' : 'client.scripts.index')
            ->with('script_operation', $operation->id);
    }

    public function progress(Request $request, int $operation): JsonResponse
    {
        $job = $this->operations($request)->findOrFail($operation);

        return response()->json([
            'status' => $job->status,
            'stage' => $job->stage,
            'message' => $job->message,
        ])->header('Cache-Control', 'no-store, private');
    }

    /** @return Builder<HostingAccount> */
    private function accounts(Request $request): Builder
    {
        $this->authorizeWorkspace($request);

        return ($request->routeIs('admin.*') ? HostingAccount::query() : $request->user()->clientAccounts())
            ->where('status', 'active');
    }

    /** @return Builder<AccountOperation> */
    private function operations(Request $request): Builder
    {
        $this->authorizeWorkspace($request);
        $operations = AccountOperation::query()->where('action', self::ACTION);
        if (! $request->routeIs('admin.*')) {
            $operations->whereIn('hosting_account_id', $request->user()->clientAccounts()->select('hosting_accounts.id'));
        }

        return $operations;
    }

    private function authorizeWorkspace(Request $request): void
    {
        abort_unless(PanelFeatureSettings::current()['script_installer_enabled'], 404);
        if (! $request->routeIs('admin.*')) {
            abort_unless($request->user()->canAccessWorkspace('client'), 403);
        }
    }
}
