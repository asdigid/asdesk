<?php

namespace App\Http\Middleware;

use App\Support\PanelSecondFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePanelSecondFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $request->routeIs('admin.mfa.challenge', 'admin.mfa.verify', 'admin.logout', 'admin.web-terminal.authorize')) {
            return $next($request);
        }

        $admin = (bool) $user->is_admin;
        $files = $request->routeIs($admin ? 'admin.file-workspace.*' : 'client.files.*');
        if (! $admin && ! $files) {
            return $next($request);
        }

        $policy = PanelSecondFactor::policy();
        $loginRequired = $admin && $policy->admin_login && ! PanelSecondFactor::verified($request, $user);
        $clientFilesRequireSecondFactor = ($policy->client_authenticator_enabled ?? true) && $policy->client_files;
        $filesRequired = $files && ($admin ? $policy->admin_files : $clientFilesRequireSecondFactor)
            && ! PanelSecondFactor::verified($request, $user, recent: true);

        if (! $loginRequired && ! $filesRequired) {
            return $next($request);
        }

        if ($admin) {
            $target = route('admin.mfa.challenge', ['files' => $files ? 1 : null], absolute: false);
        } elseif ($user->client_totp_secret) {
            $target = route('client.settings.challenge', ['files' => 1], absolute: false);
        } else {
            $target = route('client.settings.index', absolute: false).'#security';
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Authenticator verification required.', 'redirect' => $target], 423);
        }

        return redirect()->to($target);
    }
}
