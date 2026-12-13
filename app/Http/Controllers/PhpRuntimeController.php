<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpRuntimeController extends Controller
{
    public function index(): View
    {
        return view('php-runtime', [
            'websitePhpDefault' => WebsitePhpDefault::version(),
            'websitePhpVersions' => WebsitePhpDefault::availableVersions(),
        ]);
    }

    public function storeWebsiteDefault(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'website_php_version' => ['required', 'string', Rule::in(WebsitePhpDefault::availableVersions())],
        ], ['website_php_version.in' => 'Select an installed, active PHP-FPM version. Refresh PHP inventory if needed.']);

        DB::table('asdig_website_php_defaults')->upsert(
            [['id' => 1, 'version' => $input['website_php_version']]],
            ['id'],
            ['version'],
        );

        return redirect()->route('admin.php-runtime.index')->with('websitePhpStatus', 'Default PHP version for new websites saved.');
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];

        return response()->json([
            'inventory' => $facts['php_runtime'] ?? null,
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['php_runtime_scan', 'php_cli'])->latest('id')->limit(10)->get(['id', 'status', 'message', 'created_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['php_runtime_scan', 'php_cli'])],
            'version' => ['exclude_unless:action,php_cli', 'required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'revision' => ['exclude_unless:action,php_cli', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'acknowledge' => ['accepted_if:action,php_cli'],
        ]);
        $id = DB::transaction(function () use ($request, $input): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $payload = [];
            if ($input['action'] === 'php_cli') {
                $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
                $runtime = $facts['php_runtime'] ?? [];
                $selected = collect($runtime['versions'] ?? [])->firstWhere('id', $input['version']);
                if (! ($runtime['editable'] ?? false) || ! ($selected['available'] ?? false) || ($runtime['revision'] ?? null) !== $input['revision']) {
                    throw ValidationException::withMessages(['version' => 'The CLI path changed or the runtime is unavailable. Refresh before applying.']);
                }
                $payload = ['version' => $input['version'], 'revision' => $input['revision']];
            }
            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the PHP runtime worker.', 'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return response()->json(['operation_id' => $id], 202)->header('Cache-Control', 'no-store, private');
    }
}
