<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\User;
use App\Support\PanelSecondFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ClientApiLoginController extends Controller
{
    public function store(Request $request, HostingAccount $hostingAccount): JsonResponse
    {
        abort_unless(in_array($hostingAccount->status, HostingAccount::CLIENT_LOGIN_STATUSES, true), 404);
        $user = $this->clientLoginForAccount($hostingAccount);
        abort_unless($user?->canAccessWorkspace('client'), 422, 'This account has no active client portal login.');

        $plaintext = 'asdesk_login_'.bin2hex(random_bytes(32));
        DB::transaction(function () use ($hostingAccount, $plaintext): void {
            DB::table('asdig_api_login_links')->where(fn ($query) => $query
                ->where('expires_at', '<=', now())
                ->orWhere('used_at', '<', now()->subDay()))->delete();
            DB::table('asdig_api_login_links')->insert([
                'hosting_account_id' => $hostingAccount->id,
                'digest' => hash('sha256', $plaintext),
                'expires_at' => now()->addMinutes(5),
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'data' => [
                'url' => url(route('client.api-login.consume', ['token' => $plaintext], absolute: false)),
                'expires_in' => 300,
                'single_use' => true,
            ],
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    private function clientLoginForAccount(HostingAccount $account): ?User
    {
        $user = $account->login_user_id !== null
            ? User::query()->whereKey($account->login_user_id)->where('is_active', true)->first()
            : User::query()->where('linux_hosting_account_id', $account->id)->where('is_active', true)->first();

        return $user?->canAccessWorkspace('client') ? $user : null;
    }

    public function consume(Request $request, string $token): RedirectResponse
    {
        abort_unless(preg_match('/\Aasdesk_login_[a-f0-9]{64}\z/', $token) === 1, 404);
        $link = DB::table('asdig_api_login_links')->where('digest', hash('sha256', $token))
            ->whereNull('used_at')->where('expires_at', '>', now())->first();
        abort_unless($link !== null, 404);
        $consumed = DB::table('asdig_api_login_links')->where('id', $link->id)->whereNull('used_at')
            ->where('expires_at', '>', now())->update(['used_at' => now()]);
        abort_unless($consumed === 1, 404);

        $account = HostingAccount::query()->whereKey($link->hosting_account_id)
            ->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->first();
        $user = $account === null ? null : $this->clientLoginForAccount($account);
        abort_unless($user?->canAccessWorkspace('client'), 404);

        Auth::guard()->login($user);
        $request->session()->regenerate();
        $destination = 'client.dashboard';
        if (PanelSecondFactor::clientAuthenticatorAvailable() && (PanelSecondFactor::policy()->client_login ?? false)) {
            $destination = $user->client_totp_secret ? 'client.settings.challenge' : 'client.settings.index';
        }

        return to_route($destination)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
