<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireClientSecondFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->is_admin && $user->client_totp_secret &&
            $request->session()->get('client_second_factor') !== hash('sha256', $user->id.'|'.$user->client_totp_secret) &&
            ! $request->routeIs('client.settings.challenge', 'client.settings.verify', 'client.logout', 'reseller.logout')) {
            $parameters = $request->routeIs('client.files.*') ? ['files' => 1] : [];
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Authenticator verification required.', 'redirect' => route('client.settings.challenge', $parameters, absolute: false)], 423);
            }

            return to_route('client.settings.challenge', $parameters);
        }

        return $next($request);
    }
}
