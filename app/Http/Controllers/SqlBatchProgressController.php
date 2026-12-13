<?php

namespace App\Http\Controllers;

use App\Models\SqlOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SqlBatchProgressController extends Controller
{
    public function show(Request $request, int $batch): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:2', 'max:20'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $ids = array_map('intval', $data['ids']);
        sort($ids);
        abort_unless($ids[0] === $batch, 404);
        $operations = SqlOperation::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'action', 'status', 'stage', 'message', 'created_at', 'finished_at']);
        abort_unless($operations->count() === count($ids), 404);
        $rows = [];
        $completed = 0;
        $failed = 0;
        $progress = 0;
        $starts = [];
        $ends = [];
        $messages = [];
        $now = now()->getTimestamp();
        foreach ($operations as $operation) {
            abort_unless(in_array($operation->action, ['delete_database', 'delete_user', 'revoke_all'], true) && in_array($operation->status, ['queued', 'running', 'completed', 'failed'], true), 409);
            $steps = $operation->action === 'delete_database'
                ? ['queued' => 'Queued', 'validation' => 'Validate ownership', 'backup' => 'Save database backup', 'revoke' => 'Revoke assigned access', 'apply' => 'Delete database', 'verification' => 'Verify', 'complete' => 'Complete']
                : ['queued' => 'Queued', 'validation' => 'Validate ownership', 'apply' => 'Apply access change', 'verification' => 'Verify', 'complete' => 'Complete'];
            $index = array_search($operation->stage, array_keys($steps), true);
            $done = $operation->status === 'completed';
            $stopped = $operation->status === 'failed';
            $running = $operation->status === 'running';
            $completed += (int) $done;
            $failed += (int) $stopped;
            $progress += $done ? 1 : ($index === false ? 0 : $index / max(1, count($steps) - 1));
            $start = $operation->created_at?->getTimestamp();
            $end = $operation->finished_at?->getTimestamp();
            if ($start !== null) {
                $starts[] = $start;
            }
            $ends[] = $end;
            $label = $index === false ? 'Stage not confirmed' : ($done ? count($steps) : $index + 1).'/'.count($steps).' — '.$steps[$operation->stage];
            if ($done) {
                $label = count($steps).'/'.count($steps).' — Completed';
            }
            if ($stopped) {
                $label = 'Stopped — '.$label;
            }
            $rows[] = ['key' => (string) $operation->id, 'label' => $label, 'state' => $done ? 'done' : ($stopped ? 'failed' : ($running ? 'running' : 'waiting')), 'seconds' => $start !== null && $end !== null ? max(0, $end - $start) : ($running ? 0 : null), 'started' => $running ? $start : null];
            if ($stopped) {
                $messages[] = 'Operation #'.$operation->id.': '.$operation->message;
            }
        }
        $total = count($rows);
        $busy = $completed + $failed < $total;
        $success = ! $busy && $failed === 0;
        $index = $total - 1;
        foreach ($rows as $i => $row) {
            if (! in_array($row['state'], ['done', 'failed'], true)) {
                $index = $i;
                break;
            }
        }

        return response()->json([
            'kind' => 'sql-bulk', 'id' => $batch, 'name' => $total.' selected SQL resources', 'status' => $busy ? 'running' : ($success ? 'completed' : 'failed'),
            'heading' => $busy ? 'Processing selected SQL resources' : ($success ? 'Bulk processing completed' : 'Bulk processing finished — review stopped operations'),
            'stage' => $busy ? 'processing' : 'complete', 'index' => $index, 'steps' => $rows, 'busy' => $busy, 'completed' => $success, 'failed' => ! $busy && $failed > 0, 'attention' => false,
            'message' => $completed.' completed; '.$failed.' stopped; '.($total - $completed - $failed).' pending.'.($messages ? "\n".implode("\n", $messages) : ''),
            'created' => $starts ? min($starts) : null, 'finished' => ! $busy && ! in_array(null, $ends, true) ? max($ends) : null, 'server_now' => $now,
            'progress_percent' => $busy ? (int) floor($progress / $total * 100) : 100,
        ])->header('Cache-Control','no-store, private');
    }
}
