<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiIdempotency;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeAdminApiToken
{
    public function handle(Request $request, Closure $next, string $scope, ?string $mode = null): Response
    {
        if (! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS is required.'], 403)
                ->header('Cache-Control', 'no-store, private');
        }

        $plaintext = $request->bearerToken();
        if (! is_string($plaintext) || ! preg_match('/\Aasdig_[a-f0-9]{64}\z/', $plaintext)) {
            return $this->unauthorized();
        }

        $token = DB::table('asdig_admin_api_tokens')->where('digest', hash('sha256', $plaintext))->first();
        if ($token === null || $token->revoked_at !== null || Carbon::parse($token->expires_at)->lte(now())) {
            return $this->unauthorized();
        }

        $owner = User::query()->find($token->created_by);
        if ($owner === null || ! Gate::forUser($owner)->allows('accessAdmin', User::class)) {
            return $this->unauthorized();
        }

        $allowedIps = $token->allowed_ips === null
            ? []
            : json_decode($token->allowed_ips, true, flags: JSON_THROW_ON_ERROR);
        if ($allowedIps !== [] && ! in_array($request->ip(), $allowedIps, true)) {
            $response = response()->json(['message' => 'This token cannot be used from the current IP address.'], 403);
        } elseif (! in_array($scope, json_decode($token->scopes, true, flags: JSON_THROW_ON_ERROR), true)) {
            $response = response()->json(['message' => 'This token lacks the required scope.'], 403);
        } else {
            $request->attributes->set('asdig_api_token_id', (int) $token->id);
            $request->setUserResolver(static fn (): User => $owner);
            $response = $mode === 'idempotent'
                ? app(ApiIdempotency::class)->run($request, fn () => $next($request))
                : $next($request);
        }

        DB::table('asdig_admin_api_audit')->insert([
            'token_id' => $token->id,
            'actor_id' => $token->created_by,
            'event' => $scope,
            'status' => $response->getStatusCode(),
            'created_at' => now(),
        ]);

        return $this->preventCaching($response);
    }

    private function unauthorized(): Response
    {
        return $this->preventCaching(response()->json(['message' => 'A valid API token is required.'], 401)
            ->header('WWW-Authenticate', 'Bearer'));
    }

    private function preventCaching(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
