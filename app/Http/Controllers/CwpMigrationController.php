<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Models\HostingAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CwpMigrationController extends Controller
{
    public function index(Request $request): Response|JsonResponse
    {
        $input = $request->validate(['operation' => ['nullable', 'integer', 'min:1']]);
        $query = DB::table('server_settings_operations')->where('action', 'cwp_migration');
        $operation = isset($input['operation'])
            ? (clone $query)->find($input['operation'])
            : (clone $query)->latest('id')->first();
        if ($request->expectsJson()) {
            abort_unless($operation, 404);

            return response()->json([
                'status' => $operation->status,
                'stage' => $operation->stage,
                'message' => $operation->message,
            ])->header('Cache-Control', 'no-store, private');
        }

        $result = $operation?->result ? json_decode($operation->result, true) : null;
        $path = config('cwp-migration.summary');
        $contents = is_readable($path) ? @file_get_contents($path, length: 262144) : false;
        $summary = is_string($contents) ? json_decode($contents, true, 16) : null;
        $available = ($summary['version'] ?? null) === 1
            && is_int($summary['generated_at'] ?? null)
            && $summary['generated_at'] >= time() - 180
            && is_array($summary['runs'] ?? null);

        return response()->view('cwp-migration', [
            'available' => $available,
            'backups' => $available && is_array($summary['backups'] ?? null) ? $summary['backups'] : null,
            'runs' => $available ? $summary['runs'] : [],
            'skipped' => $available && ($summary['skipped'] ?? 0) > 0,
            'operation' => $operation,
            'migrationResult' => $result,
            'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending', 'suspended'])
                ->orderBy('username')->get(['id', 'username', 'primary_domain']),
            'history' => (clone $query)->latest('id')->limit(30)->get(['id', 'status', 'message']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $operation = $request->validate(['operation' => ['required', Rule::in(['plan', 'initialize', 'step'])]])['operation'];
        $rules = match ($operation) {
            'plan' => [
                'archive' => ['required', 'string', 'max:512', 'regex:~\A/root/cwp-migration/[a-zA-Z0-9][a-zA-Z0-9._-]*\.(?:tar\.gz|tgz|tar)\z~'],
                'account' => ['required', 'integer', 'min:1', Rule::exists('hosting_accounts', 'id')->whereIn('status', ['active', 'ssl_pending', 'suspended'])],
            ],
            'initialize' => [
                'plan' => ['required', 'integer', 'min:1'],
                'website_prefix' => ['required', 'string', 'max:1024'],
                'database' => ['nullable', 'array', 'max:100'],
                'database.*.path' => ['required', 'string', 'max:1024'],
                'database.*.suffix' => ['nullable', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
                'database.*.source_database' => ['nullable', 'string', 'max:64'],
                'mail' => ['nullable', 'array', 'max:100'],
                'mail.*.path' => ['required', 'string', 'max:1024'],
                'mail.*.mailbox' => ['nullable', 'email', 'max:254'],
                'dns' => ['nullable', 'array', 'max:100'],
                'dns.*.path' => ['required', 'string', 'max:1024'],
                'dns.*.zone' => ['nullable', 'string', 'max:253'],
            ],
            'step' => [
                'run' => ['required', 'string', 'regex:/\Acwp-run-[a-z0-9_]{1,32}\z/'],
                'step' => ['required', 'string', 'regex:/\A(?:status|restore|publish|rollback|before|after|finish|(?:stage-(?:database|mail|dns)|database|mail|dns-preview|dns-result|dns-apply):(?:100|[1-9][0-9]?))\z/'],
                'confirmation' => ['nullable', 'string', 'max:16'],
                'retry' => ['sometimes', 'boolean'],
            ],
        };
        $payload = $request->validate($rules);
        $payload['operation'] = $operation;
        if ($operation === 'initialize') {
            foreach (['database' => 'suffix', 'mail' => 'mailbox', 'dns' => 'zone'] as $kind => $destination) {
                $payload[$kind] = array_values(array_filter($payload[$kind] ?? [], fn (array $item): bool => ! empty($item[$destination])));
            }
            foreach ($payload['database'] as &$database) {
                if (empty($database['source_database'])) {
                    unset($database['source_database']);
                }
            }
            unset($database);
        }
        if ($operation === 'step') {
            $payload['retry'] = $request->boolean('retry');
            $payload['confirmation'] = $payload['confirmation'] ?? null;
            $token = match (true) {
                $payload['step'] === 'restore' => 'RESTORE',
                $payload['step'] === 'publish' => 'PUBLISH',
                $payload['step'] === 'rollback' => 'ROLLBACK',
                $payload['step'] === 'finish' => 'VERIFIED',
                str_starts_with($payload['step'], 'dns-apply:') => 'RESTORE',
                str_starts_with($payload['step'], 'database:'), str_starts_with($payload['step'], 'mail:') => 'IMPORT',
                default => null,
            };
            if ($token !== null && $payload['confirmation'] !== $token) {
                throw ValidationException::withMessages(['confirmation' => 'Type '.$token.' to confirm this step.']);
            }
        }

        $identifier = DB::transaction(function () use ($request, $payload): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if ($state === null || DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['operation' => 'Wait for the server worker to finish its current operation.']);
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => 'cwp_migration',
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the CWP migration worker.',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return to_route('admin.migration.cwp', ['operation' => $identifier]);
    }
}
