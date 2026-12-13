<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BindConfigurationController extends Controller
{
    public function result(Request $request, int $operation): JsonResponse
    {
        $row = DB::table('server_settings_operations')
            ->where('requested_by', $request->user()->id)
            ->where('status', 'succeeded')
            ->whereIn('action', ['bind_conf_read', 'bind_conf_review'])
            ->find($operation);
        abort_unless($row, 404);

        return response()->json(json_decode($row->result, true, 512, JSON_THROW_ON_ERROR))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['bind_conf_read', 'bind_conf_review', 'bind_conf_apply'])],
            'revision' => ['exclude_unless:action,bind_conf_review', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'draft' => ['exclude_unless:action,bind_conf_review', 'required', 'string', 'max:87384'],
            'review' => ['exclude_unless:action,bind_conf_apply', 'required', 'integer', 'min:1'],
            'confirmation' => ['exclude_unless:action,bind_conf_apply', 'required', 'in:APPLY'],
        ]);

        $id = DB::transaction(function () use ($input, $request): int {
            abort_unless(DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first(), 409, 'The server settings worker has not published its snapshot.');
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending.']);
            }

            $payload = [];
            if ($input['action'] === 'bind_conf_review') {
                $content = base64_decode($input['draft'], true);
                if ($content === false || trim($content) === '' || strlen($content) > 65536 || ! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
                    throw ValidationException::withMessages(['draft' => 'Provide a nonempty UTF-8 draft of at most 64 KiB.']);
                }
                $payload = ['content' => $content, 'revision' => $input['revision']];
            }
            if ($input['action'] === 'bind_conf_apply') {
                $review = DB::table('server_settings_operations')->where('requested_by', $request->user()->id)
                    ->where('action', 'bind_conf_review')->where('status', 'succeeded')->find($input['review']);
                $payload = $review ? json_decode($review->payload, true, 512, JSON_THROW_ON_ERROR) : [];
                $result = $review ? json_decode($review->result, true, 512, JSON_THROW_ON_ERROR) : [];
                if (! isset($payload['content'], $payload['revision'], $result['draft']) || hash('sha256', $payload['content']) !== $result['draft']) {
                    throw ValidationException::withMessages(['review' => 'Validate and review the draft before applying.']);
                }
            }

            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id,
                'action' => $input['action'],
                'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR),
                'status' => 'queued',
                'stage' => 'queued',
                'message' => 'Waiting for the BIND configuration worker.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return response()->json(['operation_id' => $id], 202)->header('Cache-Control', 'no-store, private');
    }
}
