<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailResource;
use App\Models\Reseller;
use App\Support\AccountBackupArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientManagementController extends Controller
{
    private const PAGES = ['disk', 'sftp', 'protection', 'backup', 'restore', 'cron', 'ssh-keys', 'shell'];

    private function reseller(Request $request, bool $lock = false): ?Reseller
    {
        if (! $request->routeIs('reseller.backup-workspace.*')) {
            return null;
        }

        $reseller = Reseller::forLogin($request->user(), $lock);
        abort_unless($reseller->allows('backup'), 403);

        return $reseller;
    }

    public function resellerWorkspace(Request $request)
    {
        $reseller = Reseller::forLogin($request->user());
        if (! $reseller->allows('backup')) {
            abort_if($request->hasAny(['read', 'progress', 'download', 'deletion_progress']), 403);

            return response()->view('reseller-page-backups', ['reseller' => $reseller, 'accounts' => collect(), 'page' => 'backup']);
        }

        if ($request->has('deletion_progress')) {
            $id = $request->validate(['deletion_progress' => 'required|integer|min:1'])['deletion_progress'];
            $operation = DB::table('server_settings_operations')->where('id', $id)->where('action', 'backup_delete')
                ->where('requested_by', $request->user()->id)->whereIn('payload->reseller_backup_account', $reseller->accounts()->select('id'))
                ->first(['status', 'stage']);
            abort_unless($operation, 404);

            return response()->json([
                'status' => $operation->status, 'stage' => $operation->stage, 'action' => 'backup_delete',
                'message' => match ($operation->status) {
                    'succeeded' => 'Selected backup copies removed. Operation history retained.',
                    'failed' => 'Backup deletion stopped. Check the updated history before retrying.',
                    default => 'Removing the selected backup copies.',
                },
            ])->header('Cache-Control', 'no-store, private');
        }
        if ($request->has('progress')) {
            return $this->progress($request, (int) $request->validate(['progress' => 'required|integer|min:1'])['progress']);
        }
        if ($request->has('download')) {
            return $this->download($request, (int) $request->validate(['download' => 'required|integer|min:1'])['download']);
        }
        if ($request->has('read')) {
            return $this->read($request, $request->validate(['read' => 'required|in:backup,restore'])['read']);
        }

        return response()->view('reseller-page-backups', [
            'reseller' => $reseller,
            'page' => 'backup',
            'accounts' => $this->accounts($request)->orderBy('username')->get(['id', 'username', 'primary_domain']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function resellerStore(Request $request)
    {
        $page = $request->validate(['page' => 'required|in:backup,restore'])['page'];

        return DB::transaction(function () use ($request, $page) {
            $reseller = $this->reseller($request, true);
            $accountId = $request->validate(['account' => 'required|integer|min:1'])['account'];
            $account = $reseller->accounts()->lockForUpdate()->findOrFail($accountId);
            abort_unless($account->clientBackupEnabled(), 403);
            if ($request->input('operation') === 'delete') {
                $input = $request->validate([
                    'backup_id' => 'required|integer|min:1', 'scope' => 'required|in:local,remote,both',
                    'confirmation' => 'required|in:DELETE',
                ]);
                $id = app(BackupDeletionController::class)->queueDeletion(
                    [(int) $input['backup_id']], $input['scope'], $request->user()->id, resellerAccount: $account->id,
                );

                return response()->json(['operation_id' => $id, 'backup_deletion' => true], 202)->header('Cache-Control', 'no-store, private');
            }

            return $this->store($request, $page);
        }, 3);
    }

    private function accounts(Request $request)
    {
        if ($reseller = $this->reseller($request)) {
            return $reseller->accounts()->whereIn('status', ['active', 'ssl_pending', 'suspended']);
        }

        abort_unless($request->user() && ! $request->user()->is_admin && $request->user()->canAccessWorkspace('client'), 403);

        return $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES);
    }

    private function account(Request $request, int $id): HostingAccount
    {
        return $this->accounts($request)->findOrFail($id);
    }

    private function operation(Request $request, int $id, bool $progress = false): AccountOperation
    {
        $operation = AccountOperation::query()->findOrFail($id);
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->is_admin, 403);
        $account = HostingAccount::query()->findOrFail($operation->hosting_account_id);
        if ($reseller = $this->reseller($request)) {
            abort_unless((int) $account->reseller_id === $reseller->id, 404);
            abort_unless(in_array($operation->action, ['backup', 'restore_review', 'restore_components', 'restore_database', 'restore_mailbox'], true), 404);

            return $operation;
        }

        $owned = $user->linux_hosting_account_id !== null
            ? (int) $user->linux_hosting_account_id === (int) $account->id
            : ((int) $account->login_user_id === (int) $user->id
                || ($account->login_user_id === null && Reseller::query()->where('hosting_account_id', $account->id)->where('login_user_id', $user->id)->where('is_active', true)->exists()));
        abort_unless($owned, 404);
        if (! ($progress && $account->status === 'suspended' && $operation->action === 'restore_components'
            && (int) $operation->requested_by === (int) $user->id
            && in_array(data_get($operation->payload, 'before.status'), HostingAccount::CLIENT_LOGIN_STATUSES, true))) {
            $this->account($request, (int) $operation->hosting_account_id);
        }
        abort_unless(in_array($operation->action, ['backup', 'restore_review', 'restore_components', 'restore_database', 'restore_mailbox'], true), 404);

        return $operation;
    }

    public function index(Request $request, string $page)
    {
        abort_unless(in_array($page, self::PAGES, true), 404);

        return response()->view(in_array($page, ['backup', 'restore'], true) ? 'client-backup-workspace' : 'client-management', [
            'page' => $page,
            'accounts' => $this->accounts($request)->orderBy('username')->get(['id', 'username', 'primary_domain']),
            'canOpenReseller' => $request->user()->canAccessWorkspace('reseller'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function read(Request $request, string $page)
    {
        abort_unless(in_array($page, self::PAGES, true), 404);
        $input = $request->validate(['account' => ['required', 'integer', 'min:1']]);
        $account = $this->account($request, (int) $input['account']);
        if (in_array($page, ['backup', 'restore'], true)) {
            $rows = AccountOperation::query()->where('hosting_account_id', $account->id)
                ->whereIn('action', ['backup', 'restore_review', 'restore_components', 'restore_database', 'restore_mailbox'])
                ->latest('id')->limit(200)->get();
            if (! $request->routeIs('reseller.backup-workspace.*')) {
                foreach ($rows->where('action', 'backup') as $backup) {
                    $this->reconcileBackupFile($backup);
                }
            }
            $memberships = DB::table('asdig_scheduled_backup_copies')->whereIn('account_operation_id', $rows->modelKeys())->get(['account_operation_id', 'frequency'])->groupBy('account_operation_id');
            $operations = $rows->map(function ($row) use ($memberships) {
                $types = collect($memberships->get($row->id, collect()))->pluck('frequency')->filter(fn ($type) => in_array($type, ['daily', 'weekly', 'monthly'], true))->unique()->values()->all();

                return $this->summary($row) + ['backup_types' => $types ?: ['manual']];
            });
            $schedule = DB::table('asdig_backup_schedule')->find(1);
            $ids = $schedule ? json_decode($schedule->account_ids, true) : [];
            $enrolled = in_array((int) $account->id, array_map('intval', is_array($ids) ? $ids : []), true);
            $tiers = $enrolled ? DB::table('asdig_backup_schedule_tiers')->orderBy('frequency')->get(['frequency', 'enabled', 'day', 'run_time', 'keep', 'next_run_at', 'last_run_at']) : collect();

            return response()->json(['operations' => $operations, 'backup_enabled' => $account->clientBackupEnabled(), 'automatic' => ['enrolled' => $enrolled, 'tiers' => $tiers]])
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json($this->broker($request, ['page' => $page, 'account' => (int) $account->id, 'operation' => 'read']))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $page)
    {
        abort_unless(in_array($page, self::PAGES, true), 404);
        $input = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'string', 'max:32'],
            'directory' => ['nullable', 'string', 'max:512'],
            'public_key' => ['nullable', 'string', 'max:1024'],
            'crontab' => ['nullable', 'string', 'max:65536'],
            'revision' => ['nullable', 'string', 'size:64'],
            'hostname' => ['nullable', 'string', 'max:253'],
            'path' => ['nullable', 'string', 'max:512'],
            'login' => ['nullable', 'string', 'max:32'],
            'password' => $page === 'protection' && $request->input('operation') === 'save'
                ? ['required', 'string', 'min:12', 'max:256', 'confirmed']
                : ['nullable', 'string', 'max:256'],
            'backup_id' => ['nullable', 'integer', 'min:1'],
            'review_id' => ['nullable', 'integer', 'min:1'],
            'confirmation' => ['nullable', 'string', 'max:16'],
            'acknowledge' => ['nullable', 'boolean'],
            'source_database' => ['nullable', 'string', 'max:64'],
            'suffix' => ['nullable', 'string', 'max:32'],
            'mailbox' => ['nullable', 'string', 'max:254'],
            'components' => ['required_if:operation,components', 'array', 'min:1', 'max:3'],
            'components.*' => ['required', 'distinct', Rule::in(['files', 'database', 'mailbox'])],
        ]);
        $account = $this->account($request, (int) $input['account']);
        if ($page === 'ssh-keys') {
            abort_unless($account->ssh_enabled, 403, 'Ask your administrator to enable SSH for this hosting account.');
            $input = $request->validate([
                'operation' => ['required', Rule::in(['key-add', 'key-remove'])],
                'public_key' => ['exclude_unless:operation,key-add', 'required', 'string', 'max:1024'],
                'key_id' => ['exclude_unless:operation,key-remove', 'required', 'regex:/\A[0-9a-f]{32}\z/'],
            ]);

            return response()->json($this->broker($request, $input + ['page' => $page, 'account' => (int) $account->id]))
                ->header('Cache-Control', 'no-store, private');
        }
        if (! in_array($page, ['backup', 'restore'], true)) {
            unset($input['password_confirmation']);
            $input['account'] = (int) $account->id;

            return response()->json($this->broker($request, $input + ['page' => $page]))
                ->header('Cache-Control', 'no-store, private');
        }
        $controller = app(AccountOperationController::class);
        $request->headers->set('Accept', 'application/json');
        if ($page === 'backup' && $input['operation'] === 'create') {
            if (! $account->clientBackupEnabled()) {
                throw ValidationException::withMessages(['backup' => 'Backups are disabled for this hosting package.']);
            }
            if ($request->routeIs('reseller.backup-workspace.*')) {
                $operation = $controller->enqueueDelegatedBackup($account, $request->user()->id);

                return response()->json(['operation_id' => $operation->id], 202)->header('Cache-Control', 'no-store, private');
            }
            $request->replace(['hosting_account_ids' => [(int) $account->id]]);
            $response = $controller->backupAccount($request);
        } elseif ($page === 'restore' && $input['operation'] === 'review') {
            $backup = $this->operation($request, (int) ($input['backup_id'] ?? 0));
            abort_unless((int) $backup->hosting_account_id === (int) $account->id && $backup->action === 'backup', 404);
            $response = $controller->reviewBackup($backup);
        } elseif ($page === 'restore' && in_array($input['operation'], ['files', 'database', 'mailbox', 'components'], true)) {
            $review = $this->operation($request, (int) ($input['review_id'] ?? 0));
            abort_unless((int) $review->hosting_account_id === (int) $account->id && $review->action === 'restore_review', 404);
            if ($input['operation'] === 'components') {
                $components = $input['components'];
                $database = in_array('database', $components, true);
                $mailbox = in_array('mailbox', $components, true);
                $selections = $request->validate([
                    'databases' => [$database ? 'required' : 'sometimes', 'array', 'min:1', 'max:100'],
                    'databases.*' => ['required', 'string', 'distinct', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
                    'mailboxes' => [$mailbox ? 'required' : 'sometimes', 'array', 'min:1', 'max:100'],
                    'website_domains' => ['sometimes', 'array', 'list', 'min:1', 'max:100'],
                    'website_domains.*' => ['required', 'string', 'distinct', 'max:253'],
                    'mailbox_mode' => ['sometimes', Rule::in(['existing', 'full'])],
                    'mailboxes.*' => ['required', 'string', 'max:254', 'distinct'],
                ]);
                $request->replace([
                    'confirmation' => $input['confirmation'] ?? '',
                    'acknowledge' => $input['acknowledge'] ?? false,
                    'website' => in_array('files', $components, true),
                    ...(isset($selections['website_domains']) ? ['website_domains' => $selections['website_domains']] : []),
                    'databases' => $database ? $selections['databases'] : [],
                    'mailboxes' => $mailbox ? $selections['mailboxes'] : [],
                ]);
                $response = $controller->restoreComponents($request, $review, $mailbox && ($selections['mailbox_mode'] ?? 'existing') === 'full');
            } else {
                $request->replace(collect($input)->only(['confirmation', 'acknowledge', 'source_database', 'suffix', 'mailbox'])->all());
                if ($input['operation'] === 'mailbox') {
                    abort_unless(MailResource::query()->where('hosting_account_id', $account->id)
                        ->where('kind', 'mailbox')->where('name', $input['mailbox'] ?? '')
                        ->where('managed', true)->where('present', true)->where('status', 'active')->exists(), 404);
                }
                if ($input['operation'] === 'files') {
                    $request->replace([
                        'confirmation' => $input['confirmation'] ?? '',
                        'acknowledge' => $input['acknowledge'] ?? false,
                        'website' => true, 'restore_access' => false, 'restore_mail_resources' => false,
                        'replace_credentials' => false, 'databases' => [], 'mailboxes' => [],
                    ]);
                }
                $response = match ($input['operation']) {
                    'files' => $controller->restoreComponents($request, $review),
                    'database' => $controller->restoreDatabase($request, $review),
                    'mailbox' => $controller->restoreMailbox($request, $review),
                };
            }
        } else {
            throw ValidationException::withMessages(['operation' => 'Choose an available action.']);
        }
        $data = $response->getData(true);
        $id = $data['operation_id'] ?? $data['operations'][0]['id'] ?? null;
        abort_unless(is_int($id), 503);

        return response()->json(['operation_id' => $id], 202)->header('Cache-Control', 'no-store, private');
    }

    private function summary(AccountOperation $operation): array
    {
        $deletion = data_get($operation->payload, 'backup_deletion', []);
        $missing = (bool) ($deletion['missing_detected_at'] ?? false);
        $removed = (bool) ($deletion['local_deleted'] ?? false);
        $pending = (bool) ($deletion['pending_operation_id'] ?? false);
        $available = $operation->action === 'backup' && $operation->status === 'succeeded'
            && ! $removed && ! $pending && AccountBackupArchive::available($operation);

        return [
            'id' => $operation->id, 'action' => $operation->action, 'status' => $operation->status,
            'archive_status' => $operation->action !== 'backup' ? null : ($missing ? 'Missing (archive not found)' : ($removed ? 'Deleted or expired' : ($pending ? 'Deletion pending' : ($available ? 'Available' : ($operation->status === 'succeeded' ? 'Archive unavailable' : 'Not completed'))))),
            'stage' => $operation->stage, 'created_at' => $operation->created_at?->toIso8601String(),
            'downloadable' => $available,
        ];
    }

    private function reconcileBackupFile(AccountOperation $operation): void
    {
        if ($operation->status !== 'succeeded'
            || data_get($operation->payload, 'backup_deletion.local_deleted')
            || data_get($operation->payload, 'backup_deletion.pending_operation_id')) {
            return;
        }

        $path = AccountBackupArchive::path($operation);
        if ($path !== null && ! is_link($path) && is_file($path)) {
            return;
        }

        $payload = $operation->payload ?? [];
        $payload['backup_deletion'] = array_merge($payload['backup_deletion'] ?? [], [
            'local_deleted' => true,
            'missing_detected_at' => now()->utc()->toIso8601String(),
        ]);
        $operation->payload = $payload;
        $operation->save();
    }

    public function progress(Request $request, int $id)
    {
        $operation = $this->operation($request, $id, true);
        $result = $this->summary($operation);
        // Worker exception messages and private journals are never sent to clients.
        $result['message'] = match ($operation->status) {
            'succeeded' => 'Operation completed.',
            'failed' => 'Operation stopped. Contact your administrator with operation #'.$operation->id.'.',
            'running' => 'Processing your account.',
            default => 'Waiting for the account worker.',
        };
        if ($operation->action === 'restore_review' && $operation->status === 'succeeded') {
            $report = $operation->payload['restore_review'] ?? [];
            $result['components'] = collect($report['components'] ?? [])->map(fn ($item) => [
                'name' => $item['name'], 'bytes' => $item['bytes'] ?? 0, 'checksum' => $item['checksum'] ?? '',
            ])->values();
            $result['consistency'] = $report['consistency'] ?? '';
            $result['limitations'] = $report['limitations'] ?? [];
            $archivedMailboxes = collect($report['components'] ?? [])
                ->filter(fn ($item): bool => ! empty($item['sha256'])
                    && str_starts_with($item['name'], 'mail-')
                    && str_ends_with($item['name'], '.tar.gz'))
                ->map(fn ($item): string => substr($item['name'], 5, -7));
            $result['restorable_mailboxes'] = MailResource::query()
                ->where('hosting_account_id', $operation->hosting_account_id)
                ->where('kind', 'mailbox')->where('managed', true)->where('present', true)
                ->where('status', 'active')->whereIn('name', $archivedMailboxes)
                ->orderBy('name')->pluck('name')->all();
            $localDomains = MailResource::query()
                ->where('hosting_account_id', $operation->hosting_account_id)
                ->where('kind', 'domain')->where('managed', true)->where('present', true)
                ->where('status', 'local')->pluck('name');
            $occupied = MailResource::query()->whereIn('kind', ['mailbox', 'alias'])
                ->where('present', true)->whereIn('name', $archivedMailboxes)->pluck('name');
            $result['recreatable_mailboxes'] = $archivedMailboxes->diff($occupied)
                ->filter(fn (string $address): bool => $localDomains->contains(str($address)->afterLast('@')->toString()))
                ->sort()->values()->all();
            $result['backed_up_websites'] = $report['backed_up_websites'] ?? [];
            $result['restorable_websites'] = (object) ($report['restorable_websites'] ?? []);
            $result['website_restore_blocked'] = empty($report['missing_primary_restore']) && HostingDomain::query()
                ->where('hosting_account_id', $operation->hosting_account_id)
                ->exists();
        }

        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }

    public function download(Request $request, int $id)
    {
        $operation = $this->operation($request, $id);
        abort_unless($operation->action === 'backup', 404);

        return app(AccountBackupController::class)->download($operation);
    }

    private function broker(Request $request, array $input): array
    {
        $body = json_encode($input + ['action' => 'client_management', 'actor' => (int) $request->user()->id], JSON_THROW_ON_ERROR)."\n";
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        abort_unless($socket !== false, 503, 'The client tools worker is unavailable.');
        try {
            stream_set_timeout($socket, 45);
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                abort_unless($size, 503, 'Could not reach the client tools worker.');
            }
            $line = '';
            while (strlen($line) < 2 * 1024 * 1024 && ! str_contains($line, "\n")) {
                $chunk = @fread($socket, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $line .= $chunk;
            }
            $result = json_decode($line, true);
            abort_unless(is_array($result) && array_key_exists('ok', $result), 503, 'The client tools worker did not respond.');
        } finally {
            fclose($socket);
        }
        if (! $result['ok']) {
            throw ValidationException::withMessages(['tools' => $result['message'] ?? 'The operation could not be confirmed.']);
        }

        return $result;
    }
}
