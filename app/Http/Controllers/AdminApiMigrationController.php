<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        return $this->jobResponse($result);
    }

    public function stage(Request $request, ServerToolsController $worker): JsonResponse
    {
        $input = $request->validate([
            'preflight' => ['required', 'string', 'regex:'.self::JOB_PATTERN],
            'confirmation' => ['accepted'],
        ]);
        $result = $worker->manageServerMigration($request, ['operation' => 'stage', 'preflight' => $input['preflight']]);

        return $this->jobResponse($result);
    }

    public function show(Request $request, string $job, ServerToolsController $worker): JsonResponse
    {
        abort_unless(preg_match(self::JOB_PATTERN, $job) === 1, 404);
        $status = $worker->manageServerMigration($request, ['operation' => 'status', 'job' => $job]);
        if ($status === [] || ! isset($status['state'])) {
            throw ValidationException::withMessages(['job' => 'The migration job could not be found or inspected.']);
        }

        return response()->json(['data' => $status])->header('Cache-Control', 'no-store, private');
    }

    /** @param array<string, mixed> $result */
    private function jobResponse(array $result): JsonResponse
    {
        if (! ($result['ok'] ?? false) || ! is_string($result['job'] ?? null) || preg_match(self::JOB_PATTERN, $result['job']) !== 1) {
            return response()->json(['message' => $result['message'] ?? 'The migration worker is unavailable.'], 503)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'data' => [
                'job_id' => $result['job'],
                'status_url' => route('asdig-api.v1.migrations.show', ['job' => $result['job']], absolute: false),
            ],
        ], 202)->header('Cache-Control', 'no-store, private');
    }
}
