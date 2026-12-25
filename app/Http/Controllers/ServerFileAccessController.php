<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PanelSecondFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class ServerFileAccessController extends Controller
{
    private const GRANT = 'server-file-grant';

    private const DURATION = 'server-file-duration';

    public static function revoke(Request $request): void
    {
        $request->session()->forget([self::GRANT, 'server-file-enrollment']);
    }

    public static function granted(Request $request): bool
    {
        $grant = $request->session()->get(self::GRANT);
        $user = $request->user();

        return is_array($grant) && $user && $grant['user'] === $user->getAuthIdentifier()
            && $grant['session'] === $request->session()->getId()
            && $grant['password'] === hash('sha256', $user->getAuthPassword())
            && $grant['expires'] > now()->timestamp
            && (! self::requiresCode() || ($user->client_totp_secret
                && ($grant['authenticator'] ?? null) === hash('sha256', $user->client_totp_secret)));
    }

    public static function remainingSeconds(Request $request): int
    {
        return max(0, $request->session()->get(self::GRANT.'.expires', 0) - now()->timestamp);
    }

    public function lock(Request $request): RedirectResponse
    {
        self::revoke($request);

        return redirect()->route('admin.file-workspace.explorer');
    }

    public function challenge(Request $request): Response
    {
        self::revoke($request);
        $requiresCode = self::requiresCode();

        return $this->page($requiresCode && ! $request->user()->client_totp_secret ? 'enroll' : 'verify',
            requiresCode: $requiresCode,
            minutes: $this->duration($request));
    }

    public function verify(Request $request): Response|RedirectResponse|JsonResponse
    {
        self::revoke($request);
        $user = $request->user();
        $requiresCode = self::requiresCode();
        if ($requiresCode && ! $user->client_totp_secret) {
            return $this->page('enroll', status: 422);
        }

        $key = 'server-file-mfa:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->page('retry', error: 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.', status: 429);
        }
        RateLimiter::hit($key, 300);

        $minutes = $this->duration($request);
        $duration = $request->input('duration_minutes', $minutes);
        if ((! is_int($duration) && ! is_string($duration)) || ! in_array((string) $duration, array_map('strval', PanelSecondFactor::SERVER_MODE_DURATIONS), true)) {
            return $this->page('verify', error: 'Choose an available Server mode duration.', status: 422, minutes: $minutes, requiresCode: $requiresCode);
        }
        $minutes = (int) $duration;
        $password = $request->input('password');
        $code = $request->input('code');
        if (! is_string($password) || strlen($password) > 4096 || ! Hash::check($password, $user->getAuthPassword())) {
            return $this->page('verify', error: 'Verification failed. Check your password.', status: 422, minutes: $minutes, requiresCode: $requiresCode);
        }

        try {
            [$verified, $requiresCode] = DB::transaction(function () use ($user, $code): array {
                $policy = DB::table('asdig_mfa_policy')->lockForUpdate()->find(1);
                abort_unless($policy, 503);
                $requiresCode = (bool) ($policy->server_mode ?? false);
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless($locked->canAccessWorkspace('admin') && $locked->getAuthPassword() === $user->getAuthPassword(), 403);
                if ($requiresCode) {
                    if (! is_string($code) || strlen($code) > 64 || ! $locked->client_totp_secret) {
                        throw ValidationException::withMessages(['code' => 'Admin authenticator verification required.']);
                    }
                    PanelSecondFactor::consumeCode($locked, $code);
                }

                return [$locked, $requiresCode];
            });
        } catch (ValidationException) {
            return $this->page('verify', error: 'Verification failed. Wait for a fresh Admin authenticator code.', status: 422, minutes: $minutes, requiresCode: true);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put(self::DURATION, $minutes);
        if ($requiresCode) {
            PanelSecondFactor::grant($request, $verified);
        }
        $request->session()->put(self::GRANT, [
            'user' => $verified->getAuthIdentifier(),
            'session' => $request->session()->getId(),
            'password' => hash('sha256', $verified->getAuthPassword()),
            'authenticator' => $requiresCode ? hash('sha256', $verified->client_totp_secret) : null,
            'expires' => now()->timestamp + $minutes * 60,
        ]);

        if ($request->header('X-ASDIG-Verification') === 'modal') {
            return response()->json(['verified' => true, 'csrf_token' => $request->session()->token()])
                ->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('admin.file-workspace.explorer', ['server' => 1]);
    }

    private static function requiresCode(): bool
    {
        return (bool) (PanelSecondFactor::policy()->server_mode ?? false);
    }

    private function duration(Request $request): int
    {
        $minutes = PanelSecondFactor::policy()->server_mode_duration_minutes ?? $request->session()->get(self::DURATION);
        if ($minutes === null) {
            $minutes = (int) DB::table('server_file_mfa')->where('user_id', $request->user()->id)->value('duration_minutes');
        }

        return in_array($minutes, PanelSecondFactor::SERVER_MODE_DURATIONS, true) ? $minutes : 10;
    }

    private function page(string $state, string $error = '', int $status = 200, int $minutes = 10, bool $requiresCode = true): Response
    {
        $durations = PanelSecondFactor::SERVER_MODE_DURATIONS;

        $view = view('server-file-access', compact('state', 'error', 'minutes', 'durations', 'requiresCode'));
        $modal = request()->header('X-ASDIG-Verification') === 'modal';

        return response($modal ? $view->fragment('verification') : $view, $status)
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
