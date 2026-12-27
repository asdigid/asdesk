<?php

namespace App\Http\Middleware;

use App\Contracts\CustomerWorkspaceSidebarExtension;
use App\Support\PanelSecondFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireClientSecondFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $allowedRoutes = ['client.settings.challenge', 'client.settings.verify', 'client.logout'];
        foreach (app()->tagged(CustomerWorkspaceSidebarExtension::class) as $extension) {
            $allowedRoutes[] = $extension->logoutRouteName();
        }
        if ($user && ! $user->is_admin && $user->client_totp_secret && PanelSecondFactor::clientAuthenticatorAvailable() &&
            $request->session()->get('client_second_factor') !== hash('sha256', $user->id.'|'.$user->client_totp_secret) &&
            ! $request->routeIs(...$allowedRoutes)) {
            $parameters = $request->routeIs('client.files.*') ? ['files' => 1] : [];
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Authenticator verification required.', 'redirect' => route('client.settings.challenge', $parameters, absolute: false)], 423);
            }

            return to_route('client.settings.challenge', $parameters);
        }

        return $next($request);
    }
}
