<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Contracts\BackupDeletionScopeProvider;
use App\Models\AccountOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BackupDeletionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'scope' => ['required', Rule::in(['local', 'remote', 'both'])], 'confirmation' => ['required', 'in:DELETE'],
        ]);
        $ids = array_map('intval', $input['ids']);
        $identifier = $this->queueDeletion($ids, $input['scope'], $request->user()->id);

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }

    /** @param list<int> $ids */
    public function queueDeletion(array $ids, string $scope, int $administratorId, bool $deletedAccountRetention = false, ?int $workspaceAccountId = null, ?string $workspaceKey = null): int
    {
        sort($ids);

        return DB::transaction(function () use ($ids, $scope, $administratorId, $deletedAccountRetention, $workspaceAccountId, $workspaceKey): int {
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['ids' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $backups = AccountOperation::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($backups->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'A selected backup no longer exists. Refresh the results.']);
            }
            foreach ($backups as $backup) {
                if ($backup->action !== 'backup' || $backup->status !== 'succeeded' || data_get($backup->payload, 'backup_deletion.pending_operation_id')) {
                    throw ValidationException::withMessages(['ids' => 'Select completed backups without a pending deletion.']);
                }
                if (AccountOperation::query()->whereIn('action', ['restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components'])->whereIn('status', ['queued', 'running'])->where('payload->changes->backup_id', $backup->id)->exists()) {
                    throw ValidationException::withMessages(['ids' => 'A selected backup is being used for restore. Wait for it to finish.']);
                }
            }
            $payload = [
                'ids' => $ids, 'scope' => $scope, 'confirmation' => 'DELETE',
                ...($deletedAccountRetention ? ['deleted_account_retention' => true] : []),
            ];
            if ($workspaceAccountId !== null) {
                $scoped = false;
                foreach (app()->tagged(BackupDeletionScopeProvider::class) as $provider) {
                    if ($provider->workspaceKey() !== $workspaceKey) {
                        continue;
                    }

                    $payload = $provider->scopedPayload($payload, $backups, $workspaceAccountId);
                    $scoped = true;
                    break;
                }
                abort_unless($scoped, 404);
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $administratorId, 'action' => 'backup_delete', 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting to delete the selected backup copies.',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($backups as $backup) {
                $payload = $backup->payload ?? [];
                $payload['backup_deletion']['pending_operation_id'] = $identifier;
                $payload['backup_deletion']['last_operation_id'] = $identifier;
                $backup->payload = $payload;
                $backup->save();
            }
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });
    }
}
