<?php

namespace App\Http\Controllers;

use App\AdminAppearance;
use App\Models\User;
use App\Support\ClientEmailLink;
use App\Support\ClientTotp;
use App\Support\DocumentationGuides;
use App\Support\LinuxClientLogin;
use App\Support\PanelSecondFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientSettingsController extends Controller
{
    private function client(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->is_admin && $user->clientAccounts()->exists(), 403);

        return $user;
    }

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $this->client($request);
        if ($request->query('view') === 'about') {
            return response()->view('client-about', [
                'canOpenReseller' => $user->canAccessWorkspace('reseller'),
            ])->header('Cache-Control', 'no-store, private');
        }

        if ($request->query('view') === 'support') {
            return redirect()->route('client.support.index');
        }

        if ($request->query('view') === 'troubleshooting') {
            return app(TroubleshootingController::class)->client($request);
        }
        if ($request->query('view') === 'documentation') {
            if ($request->filled('attachment')) {
                $attachment = $request->query('attachment');
                abort_unless(is_string($attachment), 404);

                return DocumentationGuides::download('client', $attachment);
            }

            return response()->view('client-documentation', [
                'canOpenReseller' => $user->canAccessWorkspace('reseller'),
            ])->header('Cache-Control', 'no-store, private');
        }

        $sessions = collect();
        if (config('session.driver') === 'database') {
            $sessions = DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)->where('last_activity', '>=', now()->timestamp - (int) config('session.lifetime') * 60)
                ->orderByDesc('last_activity')->limit(50)->get(['id', 'ip_address', 'user_agent', 'last_activity']);
        }

        return response()->view('client-settings', ['settingsUser' => $user, 'sessions' => $sessions,
            'loginEvents' => DB::table('client_login_events')->where('user_id', $user->id)->latest('id')->limit(20)->get(['ip_address', 'user_agent', 'created_at']),
            'canOpenReseller' => $user->canAccessWorkspace('reseller'), 'challenge' => false,
            'canLinkEmail' => $user->linux_hosting_account_id !== null && $user->clientAccounts()->whereNull('login_user_id')->exists(),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function password(Request $request, User $user): void
    {
        abort_if($user->linux_hosting_account_id !== null, 403, 'Linux-linked login credentials are administrator-managed.');
        $data = $request->validate(['current_password' => ['required', 'string', 'max:1024']]);
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Current password is incorrect.']);
        }
    }

    public function updateResellerAppearance(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user?->canAccessWorkspace('reseller'), 403);

        return $this->saveAppearance($request, $user, route('reseller.dashboard', absolute: false));
    }

    private function saveAppearance(Request $request, User $user, string $returnUrl): JsonResponse|RedirectResponse
    {
        $preferences = $request->validate([
            'client_theme' => ['required', 'string', Rule::in(AdminAppearance::THEMES)],
            'client_language' => ['required', 'string', Rule::in(AdminAppearance::LANGUAGES)],
        ]);
        $user->forceFill($preferences)->save();

        if (! $request->expectsJson()) {
            return redirect()->to($returnUrl)->with('client_appearance_saved', true);
        }

        return response()->json(['message' => __('asdig-client::appearance.saved')]);
    }

    public function update(Request $request, ClientEmailLink $emailLink, LinuxClientLogin $linuxLogin): JsonResponse|RedirectResponse
    {
        $user = $this->client($request);
        $data = $request->validate(['action' => ['required', 'in:profile,password,sessions,setup,enable,disable,appearance,send_email_link,confirm_email_link']]);
        if (in_array($data['action'], ['send_email_link', 'confirm_email_link'], true)) {
            $message = $data['action'] === 'send_email_link'
                ? $emailLink->send($request, $user, $linuxLogin)
                : $emailLink->confirm($request, $user);

            return response()->json(['message' => $message]);
        }

        if ($data['action'] === 'profile') {
            $profile = $request->validate(['name' => ['required', 'string', 'max:120']]);
            $user->update($profile);

            return response()->json(['message' => 'Profile updated.']);
        }
        if ($data['action'] === 'appearance') {
            return $this->saveAppearance($request, $user, route('client.settings.index', absolute: false).'#appearance');
        }
        if ($user->linux_hosting_account_id !== null && in_array($data['action'], ['setup', 'enable', 'disable'], true)) {
            $password = $request->validate(['current_password' => ['required', 'string', 'max:1024']])['current_password'];
            $username = $user->clientAccounts()->value('username');
            if (! $username || app(LinuxClientLogin::class)->authenticate($username, $password)?->id !== $user->id) {
                throw ValidationException::withMessages(['current_password' => 'Current password is incorrect.']);
            }
        } else {
            $this->password($request, $user);
        }
        if ($data['action'] === 'password') {
            $password = $request->validate(['password' => ['required', 'string', 'min:12', 'max:72', 'confirmed', 'different:current_password']]);
            if (str_contains($password['password'], chr(0)) || strlen($password['password']) > 72) {
                throw ValidationException::withMessages(['password' => 'Use up to 72 bytes without null characters.']);
            }
            $user->forceFill(['password' => $password['password'], 'remember_token' => Str::random(60)])->save();
            $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $user->password);
            $request->session()->regenerate();

            return response()->json(['message' => 'Panel password updated. Other sessions must sign in again.']);
        }
        if ($data['action'] === 'sessions') {
            abort_unless(config('session.driver') === 'database', 422, 'Session management requires database session storage.');
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();

            return response()->json(['message' => 'Other sessions signed out.']);
        }
        if ($data['action'] === 'setup') {
            abort_if((bool) $user->client_totp_secret, 422, 'Two-factor authentication is already enabled.');
            $secret = ClientTotp::secret();
            $request->session()->put('client_totp_setup', ['secret' => $secret, 'expires' => now()->addMinutes(10)->timestamp]);

            return response()->json(['message' => 'Add this setup key to your authenticator, then enter its six-digit code.', 'secret' => $secret])->header('Cache-Control', 'no-store, private');
        }
        $code = $request->validate(['code' => ['required', 'string', 'max:64']])['code'];
        $recovery = [];
        DB::transaction(function () use ($request, $user, $data, $code, &$recovery): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($data['action'] === 'enable') {
                abort_if((bool) $locked->client_totp_secret, 422);
                $setup = $request->session()->get('client_totp_setup');
                abort_unless(is_array($setup) && ($setup['expires'] ?? 0) > now()->timestamp, 422, 'Setup expired. Start again.');
                $step = ClientTotp::step($setup['secret'], $code);
                if ($step === null) {
                    throw ValidationException::withMessages(['code' => 'Authenticator code is invalid.']);
                }
                $recovery = array_map(static fn (): string => bin2hex(random_bytes(8)), range(1, 8));
                $locked->forceFill(['client_totp_secret' => $setup['secret'], 'client_totp_last_step' => $step,
                    'client_recovery_codes' => array_map(static fn (string $value): string => hash('sha256', $value), $recovery)])->save();
                $request->session()->forget('client_totp_setup');
                PanelSecondFactor::grant($request, $locked);
                $request->session()->put('client_second_factor', hash('sha256', $locked->id.'|'.$locked->client_totp_secret));
            } else {
                PanelSecondFactor::consumeCode($locked, $code);
                $locked->forceFill(['client_totp_secret' => null, 'client_totp_last_step' => null, 'client_recovery_codes' => null])->save();
                $request->session()->forget(['client_second_factor', 'panel_mfa']);
            }
        });

        return response()->json(['message' => $data['action'] === 'enable' ? 'Two-factor authentication enabled. Save these recovery codes now; each works once.' : 'Two-factor authentication disabled.', 'recovery_codes' => $recovery])->header('Cache-Control', 'no-store, private');
    }

    public function challenge(Request $request): Response
    {
        $user = $this->client($request);

        return response()->view('client-settings', ['settingsUser' => $user, 'sessions' => collect(),
            'canOpenReseller' => false, 'challenge' => true])->header('Cache-Control', 'no-store, private');
    }

    public function verify(Request $request): JsonResponse
    {
        $user = $this->client($request);
        $code = $request->validate(['code' => ['required', 'string', 'max:64']])['code'];
        $user = DB::transaction(function () use ($user, $code): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            PanelSecondFactor::consumeCode($locked, $code);

            return $locked;
        });
        $request->session()->regenerate();
        $request->session()->put('client_second_factor', hash('sha256', $user->id.'|'.$user->client_totp_secret));

        PanelSecondFactor::grant($request, $user);

        return response()->json([
            'message' => 'Verified.',
            'redirect' => route($request->boolean('files') ? 'client.files.index' : 'client.dashboard', absolute: false),
        ]);
    }
}
