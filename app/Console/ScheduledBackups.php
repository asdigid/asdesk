<?php

namespace App\Console;

use App\Http\Controllers\AccountOperationController;
use App\Http\Controllers\BackupDeletionController;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ScheduledBackups
{
    public const ACCOUNT_STATES = ['active', 'ssl_pending', 'suspended'];

    public const SELECTABLE_ACCOUNT_STATES = [...self::ACCOUNT_STATES, 'pending', 'provisioning'];

    public const MAX_ACCOUNTS = 100;

    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    public static function enroll(int $accountId): void
    {
        $schedule = DB::table('asdig_backup_schedule')->where('id', 1)->lockForUpdate()->first();
        if ($schedule === null) {
            throw ValidationException::withMessages(['scheduled_backup' => 'Set up Scheduled Backups before enrolling an account.']);
        }
        $ids = json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR);
        if (count($ids) >= self::MAX_ACCOUNTS) {
            throw ValidationException::withMessages(['scheduled_backup' => 'The scheduled backup list is full. Remove an account from Scheduled Backups or clear this option.']);
        }
        $ids[] = $accountId;
        sort($ids, SORT_NUMERIC);
        DB::table('asdig_backup_schedule')->where('id', 1)->update([
            'account_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
        ]);
    }

    public static function nextRun(CarbonImmutable $now, string $frequency, string $time, int $day = 1): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $start = match ($frequency) {
            'weekly' => $now->startOfWeek(CarbonImmutable::MONDAY),
            'monthly' => $now->startOfMonth(),
            default => $now->startOfDay(),
        };
        $candidate = self::dateInPeriod($start, $frequency, $day)->setTime($hour, $minute);
        if ($candidate->greaterThan($now)) {
            return $candidate;
        }

        $next = match ($frequency) {
            'weekly' => $start->addWeek(),
            'monthly' => $start->addMonthNoOverflow(),
            default => $start->addDay(),
        };

        return self::dateInPeriod($next, $frequency, $day)->setTime($hour, $minute);
    }

    private static function dateInPeriod(CarbonImmutable $start, string $frequency, int $day): CarbonImmutable
    {
        return match ($frequency) {
            'weekly' => $start->addDays($day - 1),
            'monthly' => $start->day($day === 0 ? $start->daysInMonth : min($day, $start->daysInMonth)),
            default => $start,
        };
    }

    private function administrator(?int $id): ?User
    {
        $user = User::query()->find($id);

        return $user && Gate::forUser($user)->allows('accessAdmin', User::class) ? $user : null;
    }

    public function run(AccountOperationController $operations): void
    {
        DB::transaction(function () use ($operations): void {
            $schedule = DB::table('asdig_backup_schedule')->where('id', 1)->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');
            $due = DB::table('asdig_backup_schedule_tiers')->where('enabled', true)
                ->where('next_run_at', '<=', $now)->orderBy('frequency')->get();
            if ($due->isEmpty()) {
                return;
            }

            $owner = $this->administrator($schedule->saved_by);
            if (! $owner) {
                DB::table('asdig_backup_schedule_tiers')->where('enabled', true)->update([
                    'enabled' => false, 'next_run_at' => null,
                    'last_result' => 'Paused because the saving administrator no longer has access.',
                ]);

                return;
            }

            $ids = json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR);
            $accounts = HostingAccount::query()->whereKey($ids)->get()->keyBy('id');
            $queued = 0;
            $skipped = [];
            foreach ($ids as $id) {
                $account = $accounts->get($id);
                if (! $account) {
                    $skipped[] = 'Account #'.$id.' no longer exists.';

                    continue;
                }
                try {
                    $operation = $operations->enqueueScheduledBackup($account, $owner->id);
                    DB::table('asdig_scheduled_backup_copies')->insert($due->map(fn (object $tier): array => [
                        'account_operation_id' => $operation->id, 'frequency' => $tier->frequency,
                    ])->all());
                    $queued++;
                } catch (ValidationException $error) {
                    $skipped[] = $account->username.': '.$error->validator->errors()->first();
                }
            }

            foreach ($due as $tier) {
                DB::table('asdig_backup_schedule_tiers')->where('frequency', $tier->frequency)->update([
                    'next_run_at' => self::nextRun($now, $tier->frequency, $tier->run_time, $tier->day),
                    'last_run_at' => $now,
                    'last_result' => "Queued {$queued} account backup(s). ".implode(' ', $skipped),
                ]);
            }
            if ($queued > 0) {
                WorkerWake::afterCommit('accounts');
            }
        });
    }

    public function prune(BackupDeletionController $deletion): void
    {
        DB::transaction(function () use ($deletion): void {
            $schedule = DB::table('asdig_backup_schedule')->where('id', 1)->lockForUpdate()->first();
            if (! $schedule->prune_local || ! ($owner = $this->administrator($schedule->saved_by))) {
                return;
            }

            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                return;
            }

            $tiers = DB::table('asdig_backup_schedule_tiers')->get()->keyBy('frequency');
            $ids = json_decode($schedule->account_ids, true, flags: JSON_THROW_ON_ERROR);
            foreach ($ids as $accountId) {
                $backups = AccountOperation::query()->where('hosting_account_id', $accountId)
                    ->where('action', 'backup')->where('status', 'succeeded')
                    ->whereIn('id', DB::table('asdig_scheduled_backup_copies')->select('account_operation_id'))
                    ->orderByDesc('id')->get(['id', 'payload']);
                $memberships = DB::table('asdig_scheduled_backup_copies')->whereIn('account_operation_id', $backups->modelKeys())
                    ->get()->groupBy('account_operation_id');
                $counts = array_fill_keys(self::FREQUENCIES, 0);
                $expired = [];
                foreach ($backups as $backup) {
                    if (data_get($backup->payload, 'backup_deletion.local_deleted') || data_get($backup->payload, 'backup_deletion.pending_operation_id')) {
                        continue;
                    }
                    $keep = false;
                    foreach ($memberships[$backup->id] as $membership) {
                        $tier = $tiers[$membership->frequency];
                        $keep = ++$counts[$tier->frequency] <= $tier->keep || ! $tier->enabled || $keep;
                    }
                    if (! $keep && ! data_get($backup->payload, 'backup_deletion.last_operation_id')
                        && ! AccountOperation::query()->whereIn('action', ['restore_review', 'restore_files', 'restore_database', 'restore_mailbox'])
                            ->whereIn('status', ['queued', 'running'])->where('payload->changes->backup_id', $backup->id)->exists()) {
                        $expired[] = $backup->id;
                        if (count($expired) === 50) {
                            break;
                        }
                    }
                }
                if ($expired !== []) {
                    $deletion->queueDeletion($expired, 'local', $owner->id);

                    return;
                }
            }
        });
    }

    public function pruneDeletedAccountRecovery(BackupDeletionController $deletion): void
    {
        DB::transaction(function () use ($deletion): void {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
            $days = $facts['backup_configuration']['deleted_account_retention_days'] ?? 0;
            if (! is_int($days) || $days < 1 || $days > 3650
                || DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                return;
            }

            $administratorId = DB::table('server_settings_operations')->where('action', 'backup_config')
                ->where('status', 'succeeded')->latest('id')->value('requested_by');
            if (! $owner = $this->administrator($administratorId === null ? null : (int) $administratorId)) {
                return;
            }

            $ids = DB::table('account_operations as backup')
                ->join('account_operations as removal', 'backup.payload->deleted_account_recovery->delete_operation_id', '=', 'removal.id')
                ->whereColumn('backup.account_username', 'removal.account_username')
                ->where('backup.action', 'backup')->where('backup.status', 'succeeded')
                ->where('backup.payload->backup_storage->storage', 'deleted_account')
                ->whereNull('backup.payload->backup_deletion->pending_operation_id')
                ->where(fn ($query) => $query->whereNull('backup.payload->backup_deletion->local_deleted')
                    ->orWhere('backup.payload->backup_deletion->local_deleted', false))
                ->where('removal.action', 'delete')->where('removal.status', 'succeeded')
                ->where('removal.finished_at', '<=', CarbonImmutable::now('UTC')->subDays($days))
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('account_operations as restore')
                        ->whereIn('restore.action', ['restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components'])
                        ->whereIn('restore.status', ['queued', 'running'])
                        ->whereColumn('restore.payload->changes->backup_id', 'backup.id');
                })
                ->orderBy('removal.finished_at')->orderBy('backup.id')->limit(50)->pluck('backup.id')
                ->map(fn ($id): int => (int) $id)->all();

            if ($ids !== []) {
                $deletion->queueDeletion($ids, 'local', $owner->id, deletedAccountRetention: true);
            }
        });
    }
}
