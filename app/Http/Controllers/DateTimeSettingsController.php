<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DateTimeSettingsController extends Controller
{
    public function index(): View
    {
        return view('date-time-settings');
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];

        return response()->json([
            'clock' => $facts['date_time'] ?? null,
            'clock_error' => $facts['date_time_error'] ?? null,
            'server_now' => now()->getTimestamp(),
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['time_scan', 'timezone'])->latest('id')->limit(10)->get(['id', 'status', 'message', 'created_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['time_scan', 'timezone'])],
            'timezone' => ['exclude_unless:action,timezone', 'required', 'string', 'max:100', 'regex:~\A[A-Za-z0-9_+/-]+\z~'],
            'revision' => ['exclude_unless:action,timezone', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'acknowledge' => ['accepted_if:action,timezone'],
        ]);
        $identifier = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $payload = [];
            if ($input['action'] === 'timezone') {
                $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
                $clock = $facts['date_time'] ?? [];
                if (($clock['revision'] ?? null) !== $input['revision'] || ! in_array($input['timezone'], $clock['timezones'] ?? [], true)) {
                    throw ValidationException::withMessages(['timezone' => 'Clock settings changed or this timezone is unavailable. Refresh the status before applying.']);
                }
                $payload = ['timezone' => $input['timezone'], 'revision' => $input['revision']];
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the date and time worker.', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
