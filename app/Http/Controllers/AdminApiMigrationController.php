<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminApiMigrationController extends Controller
{
    private const JOB_PATTERN = '/\A[a-f0-9]{32}\z/';

    public function preflight(Request $request, ServerToolsController $worker): JsonResponse
    {
        $input = $request->validate([
            'account' => ['required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', ['active', 'ssl_pending', 'suspended'])],
            'archive' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,247}\.tar\.gz\z/'],
            'sha256' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'],
        ]);
        $result = $worker->manageServerMigration($request, [
            'operation' => 'preflight',
            'account' => (int) $input['account'],
            'archive' => $input['archive'],
            'sha256' => strtolower($input['sha256']),
        ]);

        return $this->jobResponse($request, $result, 'preflight', (int) $input['account']);
    }

    public function stage(Request $request, ServerToolsController $worker): JsonResponse
    {
        $input = $request->validate([
            'preflight' => ['required', 'string', 'regex:'.self::JOB_PATTERN],
            'confirmation' => ['accepted'],
        ]);
        $tokenId = $request->attributes->get('asdig_api_token_id');
        abort_unless(is_int($tokenId), 401);
        $preflight = DB::table('asdig_admin_api_migration_jobs')
            ->where('token_id', $tokenId)
            ->where('job_id', $input['preflight'])
            ->where('operation', 'preflight')
            ->first();
        abort_unless($preflight !== null, 404);
        $result = $worker->manageServerMigration($request, ['operation' => 'stage', 'preflight' => $input['preflight']]);

        return $this->jobResponse($request, $result, 'stage', $preflight->account_id, $input['preflight']);
    }

    public function show(Request $request, string $job, ServerToolsController $worker): JsonResponse
    {
        abort_unless(preg_match(self::JOB_PATTERN, $job) === 1, 404);
        $tokenId = $request->attributes->get('asdig_api_token_id');
        abort_unless(is_int($tokenId), 401);
        $migrationJob = DB::table('asdig_admin_api_migration_jobs')
            ->where('token_id', $tokenId)
            ->where('job_id', $job)
            ->first();
        abort_unless($migrationJob !== null, 404);
        $status = $worker->manageServerMigration($request, ['operation' => 'status', 'job' => $job]);
        if ($status === [] || ! is_string($status['state'] ?? null)) {
            throw ValidationException::withMessages(['job' => 'The migration job could not be found or inspected.']);
        }
        DB::table('asdig_admin_api_migration_jobs')->where('id', $migrationJob->id)->update([
            'state' => substr($status['state'], 0, 64),
            'last_polled_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => $status])->header('Cache-Control', 'no-store, private');
    }

    /** @param array<string, mixed> $result */
    private function jobResponse(Request $request, array $result, string $operation, ?int $accountId = null, ?string $parentJobId = null): JsonResponse
    {
        if (! ($result['ok'] ?? false) || ! is_string($result['job'] ?? null) || preg_match(self::JOB_PATTERN, $result['job']) !== 1) {
            return response()->json(['message' => $result['message'] ?? 'The migration worker is unavailable.'], 503)
                ->header('Cache-Control', 'no-store, private');
        }
        $tokenId = $request->attributes->get('asdig_api_token_id');
        abort_unless(is_int($tokenId), 401);
        $state = $result['state'] ?? 'submitted';
        $state = is_string($state) && $state !== '' ? substr($state, 0, 64) : 'submitted';
        $now = now();
        DB::table('asdig_admin_api_migration_jobs')->insert([
            'token_id' => $tokenId,
            'job_id' => $result['job'],
            'operation' => $operation,
            'account_id' => $accountId,
            'parent_job_id' => $parentJobId,
            'state' => $state,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'data' => [
                'job_id' => $result['job'],
                'status_url' => route('asdig-api.v1.migrations.show', ['job' => $result['job']], absolute: false),
            ],
        ], 202)->header('Cache-Control', 'no-store, private');
    }
}
