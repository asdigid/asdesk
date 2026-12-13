<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpToolsController extends Controller
{
    public function index(): View
    {
        return view('php-tools');
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];

        return response()->json([
            'inventory' => $facts['media_tools'] ?? [],
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['ffmpeg_scan', 'ffmpeg_plan', 'ffmpeg_install'])->latest('id')->limit(20)->get(['id', 'action', 'status', 'message', 'created_at', 'finished_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['ffmpeg_scan', 'ffmpeg_plan', 'ffmpeg_install'])],
            'plan_id' => ['exclude_unless:action,ffmpeg_install', 'required', 'integer', 'min:1'],
            'revision' => ['exclude_unless:action,ffmpeg_install', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'confirmation' => ['exclude_unless:action,ffmpeg_install', 'required', 'in:INSTALL'],
            'acknowledge' => ['accepted_if:action,ffmpeg_install'],
        ]);
        $identifier = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $payload = [];
            if ($input['action'] === 'ffmpeg_install') {
                $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
                $plan = $facts['media_tools']['plan'] ?? [];
                if (($plan['tool'] ?? null) !== 'ffmpeg' || ($plan['plan_id'] ?? null) !== (int) $input['plan_id'] || ($plan['revision'] ?? null) !== $input['revision'] || ($plan['noop'] ?? true)) {
                    throw ValidationException::withMessages(['revision' => 'FFmpeg plan changed or nothing needs installation. Review a fresh plan.']);
                }
                $payload = ['plan_id' => (int) $input['plan_id'], 'revision' => $input['revision']];
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the FFmpeg worker.', 'payload' => json_encode($payload, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
