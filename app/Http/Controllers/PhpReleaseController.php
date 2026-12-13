<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpReleaseController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['php_release_scan', 'php_release_plan', 'php_release_apply'])],
            'version' => ['exclude_if:action,php_release_scan', 'required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'target' => ['exclude_if:action,php_release_scan', 'required', 'string', 'max:160', 'regex:/\A[0-9]+:8\.[2345]\.[0-9]+-[A-Za-z0-9._+~]+\z/'],
            'plan_id' => ['exclude_unless:action,php_release_apply', 'required', 'integer', 'min:1'],
            'revision' => ['exclude_unless:action,php_release_apply', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'confirmation' => ['exclude_unless:action,php_release_apply', 'required', Rule::in(['UPGRADE', 'DOWNGRADE'])],
            'acknowledge' => ['accepted_if:action,php_release_apply'],
        ]);
        $identifier = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
            $payload = [];
            if ($input['action'] !== 'php_release_scan') {
                if (! str_starts_with(explode(':', $input['target'], 2)[1], $input['version'].'.')) {
                    throw ValidationException::withMessages(['target' => 'Select a release within this PHP branch.']);
                }
                $payload = ['version' => $input['version'], 'target' => $input['target']];
                if ($input['action'] === 'php_release_plan') {
                    $branch = $facts['php_releases']['versions'][$input['version']] ?? [];
                    $choice = collect($branch['choices'] ?? [])->firstWhere('id', $input['target']);
                    if (! $choice || ($choice['relation'] ?? 'installed') === 'installed' || isset($branch['error'])) {
                        throw ValidationException::withMessages(['target' => 'Refresh releases and select an available upgrade or downgrade.']);
                    }
                } else {
                    $plan = $facts['php_release_plan'] ?? [];
                    if (($plan['version'] ?? null) !== $input['version'] || ($plan['target'] ?? null) !== $input['target'] || ($plan['plan_id'] ?? null) !== (int) $input['plan_id'] || ($plan['revision'] ?? null) !== $input['revision'] || strtoupper($plan['direction'] ?? '') !== $input['confirmation']) {
                        throw ValidationException::withMessages(['revision' => 'Release plan changed. Review a fresh plan and type its action.']);
                    }
                    $payload += ['plan_id' => (int) $input['plan_id'], 'revision' => $input['revision']];
                }
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the PHP release worker.', 'payload' => json_encode($payload, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
