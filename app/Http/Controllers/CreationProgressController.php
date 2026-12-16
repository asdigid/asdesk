<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use App\Models\SqlOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CreationProgressController extends Controller
{
    public function account(HostingAccount $hostingAccount): JsonResponse
    {
        return $this->accountProgress($hostingAccount, reseller: false);
    }

    public function resellerAccount(HostingAccount $hostingAccount): JsonResponse
    {
        return $this->accountProgress($hostingAccount, reseller: true);
    }

    private function accountProgress(HostingAccount $hostingAccount, bool $reseller): JsonResponse
    {
        $steps = ['queued' => 'Queued', 'dns' => 'DNS setup', 'linux_user' => 'Linux user', 'php' => 'PHP pool', 'nginx' => 'Website setup', 'verification' => 'PHP check', 'ssl' => 'SSL certificate', 'complete' => 'Complete'];
        $status = $hostingAccount->status;
        $phase = $hostingAccount->status === 'ssl_pending' ? 'ssl' : ($hostingAccount->provisioning_stage ?: match ($status) {
            'provisioning' => 'linux_user','ssl_pending' => 'ssl',default => 'queued'
        });
        if ($phase === 'ssl_skipped') {
            $phase = 'ssl';
        }
        $message = ($reseller ? null : $hostingAccount->provisioning_error) ?: match ($status) {
            'active' => $hostingAccount->ssl_status === 'issued' ? 'Website, DNS and HTTPS are ready.' : 'Website is ready over HTTP. SSL was not requested.',
            'ssl_pending' => 'Website is ready over HTTP. SSL is pending; HTTPS is not ready.',
            'failed' => $reseller ? 'Account setup stopped. Contact Admin to review provisioning.' : 'Account setup stopped. Review the failed stage before retrying.',
            'suspended' => 'Account is suspended. Setup is not reported as completed.',
            default => $phase === 'queued' ? 'Waiting for the root worker.' : 'Setting up '.($steps[$phase] ?? 'your account').'.',
        };

        return $this->result('account', $hostingAccount->id, $hostingAccount->primary_domain.' · '.$hostingAccount->username, $steps, $phase, $status, $message, $hostingAccount->created_at?->getTimestamp(), $this->end($hostingAccount), route($reseller ? 'reseller.accounts.show' : 'admin.hosting-accounts.show', $hostingAccount, absolute: false), $hostingAccount->getRawOriginal('setup_stage_times'), ! $hostingAccount->ssl_requested);
    }

    public function domain(HostingDomain $hostingDomain): JsonResponse
    {
        return $this->domainProgress($hostingDomain);
    }

    public function resellerDomain(Request $request, HostingDomain $hostingDomain): JsonResponse
    {
        Reseller::forLogin($request->user())->accounts()->findOrFail($hostingDomain->hosting_account_id);

        return $this->domainProgress($hostingDomain, reseller: true);
    }

    private function domainProgress(HostingDomain $hostingDomain, bool $reseller = false): JsonResponse
    {
        $steps = $hostingDomain->kind === 'alias'
            ? ['queued' => 'Queued', 'website' => 'Configure alias', 'dns' => 'Check public DNS', 'ssl' => 'SSL certificate', 'complete' => 'Complete']
            : ['queued' => 'Queued', 'website' => 'Website setup', 'php' => 'PHP check', 'dns' => 'DNS setup', 'ssl' => 'SSL certificate', 'complete' => 'Complete'];

        return $this->result('domain', $hostingDomain->id, $hostingDomain->name, $steps, $hostingDomain->stage, $hostingDomain->status, $hostingDomain->message ?: 'Waiting for the root worker.', $hostingDomain->created_at?->getTimestamp(), $this->end($hostingDomain), route($reseller ? 'reseller.domains.show' : 'admin.domains.show', $hostingDomain, absolute: false), $hostingDomain->getRawOriginal('setup_stage_times'), ! $hostingDomain->ssl_requested);
    }

    public function sql(SqlOperation $sqlOperation): JsonResponse
    {
        $steps = match ($sqlOperation->action) {
            'create_database_user' => ['queued' => 'Queued', 'validation' => 'Validation', 'database' => 'Create database', 'user' => 'Create SQL user', 'grant' => 'Grant access', 'verification' => 'Verify', 'complete' => 'Complete'],
            'create_database_existing_user' => ['queued' => 'Queued', 'validation' => 'Validation', 'database' => 'Create database', 'grant' => 'Grant existing user access', 'verification' => 'Verify', 'complete' => 'Complete'],
            'create_database' => ['queued' => 'Queued', 'validation' => 'Validation', 'apply' => 'Create database', 'verification' => 'Verify', 'complete' => 'Complete'],
            'create_user' => ['queued' => 'Queued', 'validation' => 'Validation', 'apply' => 'Create SQL user', 'verification' => 'Verify', 'complete' => 'Complete'],
            'backup_database' => ['queued' => 'Queued', 'validation' => 'Validation', 'backup' => 'Back up database', 'complete' => 'Complete'],
            'delete_database' => ['queued' => 'Queued', 'validation' => 'Validation', 'backup' => 'Backup', 'revoke' => 'Revoke access', 'apply' => 'Delete database', 'verification' => 'Verify', 'complete' => 'Complete'],
            default => ['queued' => 'Queued', 'validation' => 'Validation', 'apply' => 'Apply', 'verification' => 'Verify', 'complete' => 'Complete'],
        };

        return $this->result('sql', $sqlOperation->id, ucwords(str_replace('_', ' ', $sqlOperation->action)), $steps, $sqlOperation->stage, $sqlOperation->status, $sqlOperation->message, $sqlOperation->created_at?->getTimestamp(), $sqlOperation->finished_at?->getTimestamp(), route('admin.sql.operations.show', $sqlOperation, absolute: false));
    }

    private function end(HostingAccount|HostingDomain $model): ?int
    {
        $value = $model->getRawOriginal('setup_finished_at') ?: $model->getRawOriginal('setup_stopped_at');

        return $value ? Carbon::parse($value, 'UTC')->getTimestamp() : null;
    }

    private function result(string $kind, int $id, string $name, array $steps, ?string $stage, string $status, string $message, ?int $created, ?int $finished, string $detail, mixed $history = null, bool $skipSsl = false): JsonResponse
    {
        $completed = in_array($status, ['active', 'completed'], true);
        $attention = in_array($status, ['ssl_pending', 'dns_pending'], true);
        $failed = in_array($status, ['failed', 'suspended', 'observed'], true);
        $busy = in_array($status, ['pending', 'queued', 'provisioning', 'running'], true);
        if (! $completed && ! $attention && ! $failed && ! $busy) {
            $failed = true;
        }
        $history = is_string($history) ? json_decode($history, true) : $history;
        if ($attention) {
            $stage = $status === 'ssl_pending' ? 'ssl' : 'dns';
        }
        if (! array_key_exists($stage ?? '', $steps) && is_array($history) && array_key_exists($history['_current'] ?? '', $steps)) {
            $stage = $history['_current'];
        }
        $known = array_key_exists($stage ?? '', $steps);
        $index = $completed ? count($steps) - 1 : ($known ? array_search($stage, array_keys($steps), true) : null);
        $history = is_string($history) ? json_decode($history, true) : $history;
        $rows = [];
        foreach ($steps as $key => $label) {
            $position = count($rows);
            $entry = is_array($history) ? ($history[$key] ?? null) : null;
            $state = $completed || ($index !== null && $position < $index) ? 'done' : ($position === $index ? ($failed ? 'failed' : ($attention ? 'attention' : 'running')) : 'waiting');
            if ($key === 'ssl' && $skipSsl && ($completed || ($index !== null && $position <= $index))) {
                $state = 'skipped';
            }
            $rows[] = ['key' => $key, 'label' => $label, 'state' => $state, 'seconds' => is_array($entry) ? (int) ($entry['elapsed'] ?? 0) : null, 'started' => is_array($entry) && ($history['_current'] ?? null) === $key && ($history['_running'] ?? false) ? ($entry['start'] ?? null) : null];
        }

        return response()->json(['kind' => $kind, 'id' => $id, 'name' => $name, 'status' => $status, 'stage' => $stage, 'index' => $index, 'steps' => $rows, 'busy' => $busy, 'completed' => $completed, 'attention' => $attention, 'failed' => $failed, 'message' => $message, 'created' => $created, 'finished' => $finished, 'server_now' => now()->getTimestamp(), 'detail_url' => $detail])->header('Cache-Control', 'no-store, private');
    }
}
