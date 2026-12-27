<?php

namespace App\Http\Controllers;

use App\Contracts\WorkspaceAccessProvider;
use App\Models\User;
use App\Support\LinuxClientLogin;
use App\Support\PanelSecondFactor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminSessionController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        $area = $this->requestedArea($request);
        if (($user = $request->user()) && ($destination = $this->destination($user, $area))) {
            return to_route($destination);
        }

        return view('admin-login', ['loginArea' => $area ?? 'panel']);
    }

    public function store(Request $request, LinuxClientLogin $linuxLogin): RedirectResponse
    {
        $area = $this->requestedArea($request);
        $destination = null;
        $emailInput = $request->input('email');
        $normalizedEmail = is_string($emailInput) ? Str::lower(trim($emailInput)) : '';
        $accountKey = 'asdig:admin:account:'.hash('sha256', $normalizedEmail.'|'.$request->ip());
        $ipKey = 'asdig:admin:ip:'.hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($accountKey, 5) || RateLimiter::tooManyAttempts($ipKey, 30)) {
            abort(429, 'Too many sign-in attempts. Try again in one minute.');
        }

        RateLimiter::hit($accountKey, 60);
        RateLimiter::hit($ipKey, 60);

        $acceptsUsername = $area === null || $area === 'client';
        $usesUsername = $acceptsUsername && ! str_contains($normalizedEmail, '@');
        $validated = $request->validate([
            'email' => $usesUsername
                ? ['bail', 'required', 'string', 'regex:/\A[a-z][a-z0-9_]{2,15}\z/i']
                : ['bail', 'required', 'string', 'max:254', 'email'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $guard = Auth::guard();
        if ($usesUsername) {
            $user = $linuxLogin->authenticate($normalizedEmail, $validated['password']);
            $authenticated = $user?->canAccessWorkspace('client') ?? false;
            if ($authenticated) {
                $guard->login($user);
                $destination = 'client.dashboard';
            }
        } else {
            $authenticated = $guard->attemptWhen([
                'email' => $normalizedEmail,
                'password' => $validated['password'],
                'is_active' => true,
                'linux_hosting_account_id' => null,
            ], function (User $user) use ($area, &$destination): bool {
                $destination = $this->destination($user, $area);

                return $destination !== null;
            });
        }

        if (! $authenticated && $area === 'client' && ! $usesUsername) {
            $user = $linuxLogin->authenticateContactEmail($normalizedEmail, $validated['password']);
            $authenticated = $user?->canAccessWorkspace('client') ?? false;
            if ($authenticated) {
                $guard->login($user);
                $destination = 'client.dashboard';
            }
        }

        if (! $authenticated) {
            throw ValidationException::withMessages([
                'email' => match ($area) {
                    'admin' => 'These credentials do not match an active administrator account.',
                    null => 'These credentials do not match an active panel login.',
                    default => 'These credentials do not match an active '.$area.' login.',
                },
            ]);
        }

        $request->session()->forget(['panel_mfa', 'terminal_mfa', 'security_settings_mfa', 'admin_mfa_setup']);
        $request->session()->regenerate();
        RateLimiter::clear($accountKey);

        if ($area === 'admin' && PanelSecondFactor::policy()->admin_login) {
            return to_route('admin.mfa.challenge');
        }

        if ($area === 'client' && PanelSecondFactor::clientAuthenticatorAvailable() && (PanelSecondFactor::policy()->client_login ?? false)) {
            return $request->user()->client_totp_secret
                ? to_route('client.settings.challenge')
                : redirect()->to(route('client.settings.index', absolute: false).'#security');
        }

        return to_route($destination);
    }

    private function requestedArea(Request $request): ?string
    {
        if ($request->routeIs('login', 'admin.login.store')) {
            return 'admin';
        }
        if ($request->routeIs('client.login', 'client.login.store')) {
            return 'client';
        }

        foreach (app()->tagged(WorkspaceAccessProvider::class) as $provider) {
            $workspace = $provider->workspaceKey();
            if ($request->routeIs($workspace.'.login', $workspace.'.login.store')) {
                return $workspace;
            }
        }

        return null;
    }

    private function destination(User $user, ?string $area): ?string
    {
        $workspaces = $area === null
            ? [...array_map(static fn (WorkspaceAccessProvider $provider): string => $provider->workspaceKey(), iterator_to_array(app()->tagged(WorkspaceAccessProvider::class))), 'client']
            : [$area];
        foreach ($workspaces as $workspace) {
            if ($user->canAccessWorkspace($workspace)) {
                $destination = $workspace.'.dashboard';
                if (Route::has($destination)) {
                    return $destination;
                }
            }
        }

        return null;
    }

    public function destroy(Request $request): RedirectResponse
    {
        $logoutRoute = $request->route()?->getName();
        $workspaceLoginRoute = null;
        foreach (app()->tagged(WorkspaceAccessProvider::class) as $provider) {
            $workspace = $provider->workspaceKey();
            if ($logoutRoute === $workspace.'.logout') {
                $candidate = $workspace.'.login';
                if (Route::has($candidate)) {
                    $workspaceLoginRoute = $candidate;
                }
                break;
            }
        }

        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($workspaceLoginRoute ?? match (true) {
            $logoutRoute === 'client.logout' => 'client.login',
            default => 'login',
        });
    }
}
