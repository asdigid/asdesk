<?php

namespace Tests\Feature;

use App\Console\ScheduledBackups;
use App\Http\Controllers\BackupDeletionController;
use App\Models\AccountOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeletedAccountRecoveryRetentionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_retention_only_queues_recovery_backups_after_successful_deletion_cutoff(): void
    {
        $administrator = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $destination = ['backup_storage' => ['storage' => 'deleted_account']];
        $makeOperation = function (string $action, array $attributes = []) use ($administrator): AccountOperation {
            return AccountOperation::query()->forceCreate([
                'account_username' => 'testsite',
                'requested_by' => $administrator->id,
                'action' => $action,
                'status' => 'succeeded',
                'stage' => 'complete',
                'payload' => [],
                'finished_at' => now('UTC')->subDays(40),
                ...$attributes,
            ]);
        };
        $expiredDeletion = $makeOperation('delete');
        $recentDeletion = $makeOperation('delete', ['finished_at' => now('UTC')->subDays(2)]);
        $failedDeletion = $makeOperation('delete', ['status' => 'failed']);
        $backup = fn (AccountOperation $deletion) => $makeOperation('backup', ['payload' => [
            ...$destination,
            'deleted_account_recovery' => ['delete_operation_id' => $deletion->id],
        ]]);
        $expired = $backup($expiredDeletion);
        $backup($recentDeletion);
        $backup($failedDeletion);
        $makeOperation('backup', ['payload' => $destination]);
        $scheduled = $makeOperation('backup', ['payload' => $destination]);
        DB::table('asdig_scheduled_backup_copies')->insert(['account_operation_id' => $scheduled->id, 'frequency' => 'daily']);
        DB::table('server_settings_operations')->insert([
            'requested_by' => $administrator->id,
            'action' => 'backup_config',
            'status' => 'succeeded',
            'stage' => 'complete',
            'message' => 'Saved backup configuration.',
            'payload' => '{}',
        ]);
        $setRetention = fn (int $days) => DB::table('server_settings_states')->updateOrInsert(['id' => 1], [
            'facts' => json_encode(['backup_configuration' => ['deleted_account_retention_days' => $days]], JSON_THROW_ON_ERROR),
            'checked_at' => now('UTC'),
        ]);

        $setRetention(0);
        app(ScheduledBackups::class)->pruneDeletedAccountRecovery(app(BackupDeletionController::class));
        $this->assertDatabaseMissing('server_settings_operations', ['action' => 'backup_delete']);

        $setRetention(30);
        app(ScheduledBackups::class)->pruneDeletedAccountRecovery(app(BackupDeletionController::class));

        $queued = DB::table('server_settings_operations')->where('action', 'backup_delete')->sole();
        $this->assertSame([
            'ids' => [$expired->id],
            'scope' => 'local',
            'confirmation' => 'DELETE',
            'deleted_account_retention' => true,
        ], json_decode($queued->payload, true, flags: JSON_THROW_ON_ERROR));
    }
}
