<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ClientTotp;
use App\Support\PanelSecondFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PanelSecondFactorController extends Controller
{
    public function challenge(Request $request): Response
    {
        return response()->view('admin-mfa-challenge', [
            'enrolled' => (bool) $request->user()->client_totp_secret,
            'files' => $request->boolean('files'),
            'settings' => $request->boolean('settings'),
            'terminal' => $request->boolean('terminal'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function verify(Request $request): RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:64']])['code'];
        $user = DB::transaction(function () use ($request, $code): User {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            PanelSecondFactor::consumeCode($user, $code);

            return $user;
        });
        $request->session()->regenerate();
        PanelSecondFactor::grant($request, $user);

        if ($request->boolean('terminal')) {
            PanelSecondFactor::grant($request, $user, key: 'terminal_mfa');

            return to_route('admin.web-terminal.show');
        }

        if ($request->boolean('settings')) {
            PanelSecondFactor::grant($request, $user, key: 'security_settings_mfa');

            return to_route('admin.asdig-settings.index', ['section' => 'security']);
        }

        return to_route($request->boolean('files') ? 'admin.file-workspace.index' : 'admin.dashboard');
    }

    public function enroll(Request $request): Response
    {
        $data = $request->validate([
            'action' => ['required', 'in:setup,enable'],
            'current_password' => ['required', 'string', 'max:1024', 'current_password'],
            'code' => ['required_if:action,enable', 'nullable', 'digits:6'],
        ]);

        $user = $request->user();
        if ($user->client_totp_secret
            && ! PanelSecondFactor::verified($request, $user, recent: true, key: 'security_settings_mfa')) {
            throw ValidationException::withMessages(['policy' => 'Verify your current authenticator before replacing it.']);
        }
        $previous = hash('sha256', (string) $user->client_totp_secret);
        if ($data['action'] === 'setup') {
            $setup = ['user' => $user->id, 'previous' => $previous, 'secret' => ClientTotp::secret(), 'expires' => now()->addMinutes(10)->timestamp];
            $request->session()->put('admin_mfa_setup', $setup);

            return $this->enrollmentPage(['setupKey' => $setup['secret']]);
        }

        $setup = $request->session()->get('admin_mfa_setup');
        abort_unless(is_array($setup) && $setup['user'] === $user->id && ($setup['previous'] ?? null) === $previous && $setup['expires'] > now()->timestamp, 422, 'Setup expired. Start again.');
        $step = ClientTotp::step($setup['secret'], (string) $data['code']);
        if ($step === null) {
            return $this->enrollmentPage(['setupKey' => $setup['secret'], 'setupError' => 'The authenticator code is invalid.'], 422);
        }

        $codes = array_map(static fn (): string => bin2hex(random_bytes(8)), range(1, 8));
        $user = DB::transaction(function () use ($request, $user, $setup, $step, $codes, $previous): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($locked->can('accessAdmin', User::class)
                && $locked->getAuthPassword() === $user->getAuthPassword(), 403);
            abort_unless(hash_equals($previous, hash('sha256', (string) $locked->client_totp_secret)), 409, 'Authenticator changed. Start again.');
            if ($locked->client_totp_secret
                && ! PanelSecondFactor::verified($request, $locked, recent: true, key: 'security_settings_mfa')) {
                throw ValidationException::withMessages(['policy' => 'Verify your current authenticator before replacing it.']);
            }
            $locked->forceFill([
                'client_totp_secret' => $setup['secret'],
                'client_totp_last_step' => $step,
                'client_recovery_codes' => array_map(static fn (string $code): string => hash('sha256', $code), $codes),
            ])->save();

            return $locked;
        });
        $request->session()->forget(['admin_mfa_setup', 'terminal_mfa']);
        $request->session()->regenerate();
        PanelSecondFactor::grant($request, $user);

        PanelSecondFactor::grant($request, $user, key: 'security_settings_mfa');

        return $this->enrollmentPage(['recoveryCodes' => $codes]);
    }

    public function save(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:1024', 'current_password'],
            'server_mode_duration_minutes' => ['sometimes', 'required', 'integer', Rule::in(PanelSecondFactor::SERVER_MODE_DURATIONS)],
        ]);
        $requirements = [
            'admin_login' => $request->boolean('admin_login'),
            'admin_files' => $request->boolean('admin_files'),
            'client_login' => $request->boolean('client_authenticator_enabled') && $request->boolean('client_login'),
            'client_files' => $request->boolean('client_authenticator_enabled') && $request->boolean('client_files'),
            'server_mode' => $request->boolean('server_mode'),
            'web_terminal' => $request->boolean('web_terminal'),
            'api_tokens' => $request->boolean('api_tokens'),
        ];
        $policy = $requirements + [
            'client_authenticator_enabled' => $request->boolean('client_authenticator_enabled'),
        ];

        DB::transaction(function () use ($request, $policy, $requirements, $validated): void {
            $current = DB::table('asdig_mfa_policy')->lockForUpdate()->find(1);
            abort_unless($current, 503);
            $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->can('accessAdmin', User::class)
                && $actor->getAuthPassword() === $request->user()->getAuthPassword(), 403);
            if (($actor->client_totp_secret || in_array(true, $requirements, true))
                && ! PanelSecondFactor::verified($request, $actor, recent: true, key: 'security_settings_mfa')) {
                throw ValidationException::withMessages(['policy' => 'Verify your authenticator again before changing the policy.']);
            }
            if (in_array(true, $requirements, true) && User::query()
                ->where('is_admin', true)->where('is_active', true)->whereNull('client_totp_secret')->exists()) {
                throw ValidationException::withMessages(['policy' => 'Every active administrator must enroll before administrator 2FA can be required.']);
            }

            if (isset($validated['server_mode_duration_minutes'])) {
                $policy['server_mode_duration_minutes'] = (int) $validated['server_mode_duration_minutes'];
            }

            DB::table('asdig_mfa_policy')->where('id', 1)->update($policy);
        });

        return to_route('admin.asdig-settings.index', ['section' => 'security'])->with('mfa_saved', true);
    }

    private function enrollmentPage(array $data, int $status = 200): Response
    {
        return response()->view('admin-mfa-enrollment', $data, $status)->header('Cache-Control', 'no-store, private');
    }
}
