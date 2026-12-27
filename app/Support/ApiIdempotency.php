<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApiIdempotency
{
    /** @param callable(): JsonResponse $callback */
    public function run(Request $request, callable $callback): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9._:-]{8,128}\z/', $key) !== 1) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => 'Send an Idempotency-Key header containing 8 to 128 letters, numbers, dots, underscores, colons, or hyphens.',
            ]);
        }
        $tokenId = $request->attributes->get('asdig_api_token_id');
        abort_unless(is_int($tokenId), 401);
        $keyDigest = hash('sha256', $key);
        $requestDigest = hash('sha256', $request->method().'|'.$request->path().'|'.($request->getQueryString() ?? '').'|'.$request->getContent());

        return DB::transaction(function () use ($callback, $tokenId, $keyDigest, $requestDigest): JsonResponse {
            DB::table('asdig_admin_api_idempotency')->where('expires_at', '<=', now())->delete();
            $created = DB::table('asdig_admin_api_idempotency')->insertOrIgnore([
                'token_id' => $tokenId,
                'key_digest' => $keyDigest,
                'request_digest' => $requestDigest,
                'expires_at' => now()->addDay(),
                'created_at' => now(),
            ]);
            $existing = DB::table('asdig_admin_api_idempotency')->where('token_id', $tokenId)
                ->where('key_digest', $keyDigest)->lockForUpdate()->first();
            abort_unless($existing !== null, 409);
            if ($created === 0) {
                if (! hash_equals($existing->request_digest, $requestDigest)) {
                    return response()->json(['message' => 'This Idempotency-Key was already used with a different request.'], 409)
                        ->header('Cache-Control', 'no-store, private');
                }
                if ($existing->response_body === null || $existing->response_status === null) {
                    return response()->json(['message' => 'The original request is still being processed. Retry with the same Idempotency-Key.'], 409)
                        ->header('Retry-After', '1')->header('Cache-Control', 'no-store, private');
                }

                return response()->json(json_decode($existing->response_body, true, flags: JSON_THROW_ON_ERROR), $existing->response_status)
                    ->header('Cache-Control', 'no-store, private');
            }

            $response = $callback();
            if ($response->getStatusCode() >= 500) {
                DB::table('asdig_admin_api_idempotency')->where('id', $existing->id)->delete();

                return $response->header('Cache-Control', 'no-store, private');
            }
            DB::table('asdig_admin_api_idempotency')->where('id', $existing->id)->update([
                'response_body' => json_encode($response->getData(true), JSON_THROW_ON_ERROR),
                'response_status' => $response->getStatusCode(),
            ]);

            return $response->header('Cache-Control', 'no-store, private');
        }, 3);
    }
}
