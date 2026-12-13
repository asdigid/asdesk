<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailResource;
use App\Models\SqlDatabase;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientPortalController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_if($user->is_admin || ! $user->is_active, 403);

        $accounts = $user->clientAccounts()->orderBy('username')->paginate(20);
        abort_if($accounts->total() === 0, 403);

        $filters = $request->validate([
            'account' => ['nullable', 'integer', 'min:1'],
            'period' => ['nullable', 'in:current,previous'],
        ]);
        // Select through the authenticated owner's relation; foreign IDs return 404.
        $selectedAccount = isset($filters['account'])
            ? $user->clientAccounts()->whereKey($filters['account'])->firstOrFail()
            : $user->clientAccounts()->orderBy('username')->firstOrFail();
        $accountId = $selectedAccount->id;
        $dashboard = [
            'account' => $selectedAccount,
            'choices' => $user->clientAccounts()->orderBy('username')->get(['id', 'username', 'primary_domain']),
            'period' => $filters['period'] ?? 'current',
            'mailboxes' => MailResource::query()->where('hosting_account_id', $accountId)
                ->where('kind', 'mailbox')->where('managed', true)->where('present', true)->count(),
            'mysql' => SqlDatabase::query()->where('hosting_account_id', $accountId)
                ->where('managed', true)->where('present', true)->count(),
            'domains' => HostingDomain::query()->where('hosting_account_id', $accountId)->where('kind', 'addon')->whereNotIn('status', ['deleted', 'failed'])->count(),
            'subdomains' => HostingDomain::query()->where('hosting_account_id', $accountId)->where('kind', 'subdomain')->whereNotIn('status', ['deleted', 'failed'])->count(),
            'connectionIp' => $request->ip(),
            'time' => now()->utc()->format('Y-m-d H:i:s'),
        ];

        $month = ($dashboard['period'] === 'previous' ? now('UTC')->startOfMonth()->subMonth() : now('UTC'))->format('Y-m');
        $dashboard['usage'] = [];
        foreach (['disk' => ['current', 1048576], 'bandwidth' => [$month, 1073741824]] as $metric => [$period, $unit]) {
            $sample = DB::table('reseller_usage_samples')->where('hosting_account_id', $accountId)->where('metric', $metric)->where('period', $period)->first(['bytes', 'measured_at']);
            $dashboard['usage'][$metric] = $sample ? ['value' => (float) $sample->bytes / $unit, 'measured_at' => $sample->measured_at] : null;
        }

        $dashboard['services'] = [];
        $dashboard['servicesCheckedAt'] = null;
        $dashboard['certificate'] = null;
        $state = DB::table('server_settings_states')->where('id', 1)->value('facts');
        $facts = json_decode($state ?? '{}', true) ?? [];
        $inventory = $facts['startup_services'] ?? $facts['service_monitor'] ?? [];
        foreach ($inventory['services'] ?? [] as $service) {
            $label = ['nginx.service' => 'Web', 'mariadb.service' => 'Database', 'postfix.service' => 'Mail delivery', 'dovecot.service' => 'Mailbox access', 'named.service' => 'DNS'][$service['id'] ?? ''] ?? null;
            if ($label && ! empty($service['installed'])) {
                $dashboard['services'][] = ['name' => $label, 'status' => in_array($service['state'] ?? '', ['active', 'inactive', 'failed', 'activating'], true) ? $service['state'] : 'unknown'];
            }
        }
        $dashboard['servicesCheckedAt'] = $inventory['checked_at'] ?? null;
        foreach ($facts['ssl_workspace']['rows'] ?? [] as $certificate) {
            if (($certificate['id'] ?? '') === 'account-'.$accountId && ($certificate['hostname'] ?? '') === $selectedAccount->primary_domain && ($certificate['owner'] ?? '') === $selectedAccount->username) {
                $dashboard['certificate'] = array_intersect_key($certificate, array_flip(['notAfter', 'issuer', 'renewal']));
                break;
            }
        }

        $accountOperations = AccountOperation::query()->where('hosting_account_id', $accountId);
        $dashboard['recentOperations'] = (clone $accountOperations)->latest('id')->limit(8)
            ->get(['id', 'action', 'status', 'created_at', 'finished_at']);
        $dashboard['queued'] = (clone $accountOperations)->where('status', 'queued')->count();
        $dashboard['running'] = (clone $accountOperations)->where('status', 'running')->count();
        $failedOperations = (clone $accountOperations)->where('status', 'failed')->where('updated_at', '>=', now()->subDay());
        $dashboard['failedDay'] = (clone $failedOperations)->count();
        $dashboard['failedOperations'] = $request->query('operations') === 'failed'
            ? $failedOperations->latest('id')->paginate(20, ['id', 'action', 'status', 'created_at', 'finished_at'], 'failure_page')
                ->withQueryString()->fragment('dashboard-operations')
            : null;
        $lastBackup = (clone $accountOperations)->where('action', 'backup')->where('status', 'succeeded')->latest('id')
            ->first(['id', 'created_at', 'finished_at', 'payload']);
        // Only expose safe display fields, never backup paths, worker messages or journals.
        $dashboard['lastBackup'] = $lastBackup ? [
            'time' => ($lastBackup->finished_at ?? $lastBackup->created_at)?->utc()->format('Y-m-d H:i'),
            'localDeleted' => (bool) data_get($lastBackup->payload, 'backup_deletion.local_deleted'),
            'deletionPending' => (bool) data_get($lastBackup->payload, 'backup_deletion.pending_operation_id'),
        ] : null;
        $dashboard['latestBackupStatus'] = (clone $accountOperations)->where('action', 'backup')->latest('id')->value('status');
        $dashboard['nextBackup'] = null;
        $dashboard['backupScheduleState'] = 'Unavailable';
        try {
            $schedule = DB::table('asdig_backup_schedule')->find(1);
            $enrolled = $schedule && in_array((int) $accountId, array_map('intval', json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR)), true);
            $dashboard['backupScheduleState'] = $enrolled ? 'No enabled schedule' : 'Not enrolled';
            if ($enrolled) {
                $dashboard['nextBackup'] = DB::table('asdig_backup_schedule_tiers')->where('enabled', true)->whereNotNull('next_run_at')->min('next_run_at');
                if ($dashboard['nextBackup']) {
                    $dashboard['backupScheduleState'] = 'Scheduled';
                }
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
        $dashboard['sessions'] = collect();
        $dashboard['sessionsAvailable'] = false;
        if (config('session.driver') === 'database') {
            try {
                $dashboard['sessions'] = DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('last_activity', '>=', now()->timestamp - (int) config('session.lifetime') * 60)
                    ->orderByDesc('last_activity')->limit(5)->get(['ip_address', 'last_activity']);
                $dashboard['sessionsAvailable'] = true;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        $dashboard['maintenance'] = [];
        $dashboard['maintenanceAvailable'] = false;
        try {
            foreach (ServiceHealthMaintenanceController::windows() as $window) {
                if (($window['ends'] ?? 0) <= time() || ! is_int($window['starts'] ?? null) || ! is_int($window['ends'] ?? null)) {
                    continue;
                }
                $checks = array_values(array_intersect($window['checks'] ?? [], array_keys(ServiceHealthMaintenanceController::CHECKS)));
                if ($checks === []) {
                    continue;
                }
                $dashboard['maintenance'][] = [
                    'services' => implode(', ', array_map(static fn ($key) => ServiceHealthMaintenanceController::CHECKS[$key], $checks)),
                    'starts' => gmdate('Y-m-d H:i', $window['starts']),
                    'ends' => gmdate('Y-m-d H:i', $window['ends']),
                    'active' => $window['starts'] <= time(),
                ];
            }
            $dashboard['maintenanceAvailable'] = true;
        } catch (\Throwable $exception) {
            report($exception);
        }

        return response()->view('client-portal', [
            'accounts' => $accounts,
            'canOpenReseller' => $user->canAccessWorkspace('reseller'),
            'dashboard' => $dashboard,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function saveLogin(Request $request, HostingAccount $hostingAccount): RedirectResponse
    {
        $data = $request->validate([
            'action' => 'required|in:link,create,unlink,reset_password',
            'email' => 'exclude_unless:action,link,create|required|email|max:254',
            'password' => 'exclude_unless:action,create,reset_password|required|string|min:12|max:72|confirmed',
        ]);

        if (isset($data['password']) && (strlen($data['password']) > 72 || str_contains($data['password'], chr(0)))) {
            throw ValidationException::withMessages(['password' => 'Use a password of up to 72 bytes without null characters.']);
        }

        try {
            DB::transaction(function () use ($data, $hostingAccount): void {
                $account = HostingAccount::query()->lockForUpdate()->findOrFail($hostingAccount->id);
                if ($data['action'] === 'unlink') {
                    $account->loginUser()->dissociate();
                    $account->save();

                    return;
                }

                if ($data['action'] === 'reset_password') {
                    $login = $account->loginUser()->lockForUpdate()->first();
                    if ($login === null || ! $login->is_active || $login->is_admin || $login->linux_hosting_account_id !== null) {
                        throw ValidationException::withMessages(['password' => 'An active client login is required.']);
                    }

                    $login->forceFill(['password' => $data['password'], 'remember_token' => null])->save();

                    return;
                }

                if ($account->login_user_id !== null) {
                    throw ValidationException::withMessages(['email' => 'Remove the current client login before linking a different one.']);
                }

                $email = strtolower(trim($data['email']));
                $user = User::query()->where('email', $email)->whereNull('linux_hosting_account_id')->lockForUpdate()->first();
                if ($data['action'] === 'create') {
                    if ($user !== null) {
                        throw ValidationException::withMessages(['email' => 'This email already has a panel login. Choose Link existing login.']);
                    }
                    $user = new User;
                    $user->forceFill([
                        'name' => $account->contact_name ?: $account->username,
                        'email' => $email,
                        'password' => $data['password'],
                        'is_admin' => false,
                        'is_active' => true,
                    ])->save();
                } elseif ($user === null || $user->is_admin || ! $user->is_active) {
                    throw ValidationException::withMessages(['email' => 'Choose an active customer panel login.']);
                }

                $account->loginUser()->associate($user);
                $account->save();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This email already has a panel login. Choose Link existing login.']);
        }

        return to_route('admin.hosting-accounts.show', $hostingAccount)->with('client_login_status', $data['action'] === 'reset_password' ? 'Client panel password updated.' : 'Client workspace access updated.');
    }
}
