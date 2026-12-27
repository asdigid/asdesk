<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PanelSecondFactor
{
    public const SERVER_MODE_DURATIONS = [5, 10, 15, 30, 60];

    public static function policy(): object
    {
        return DB::table('asdig_mfa_policy')->find(1)
            ?? throw new \RuntimeException('ASDIG two-factor policy is missing.');
    }

    public static function clientAuthenticatorAvailable(): bool
    {
        return (bool) (self::policy()->client_authenticator_enabled ?? true);
    }

    public static function grant(Request $request, User $user, string $key = 'panel_mfa'): void
    {
        $request->session()->put($key, [
            'identity' => self::identity($user),
            'verified_at' => now()->timestamp,
        ]);
    }

    public static function verified(Request $request, User $user, bool $recent = false, string $key = 'panel_mfa'): bool
    {
        $grant = $request->session()->get($key);

        return $user->client_totp_secret && is_array($grant)
            && hash_equals(self::identity($user), $grant['identity'])
            && (! $recent || $grant['verified_at'] > now()->subMinutes(10)->timestamp);
    }

    private static function identity(User $user): string
    {
        return hash('sha256', $user->id.'|'.$user->getAuthPassword().'|'.$user->client_totp_secret);
    }

    // Call inside a transaction with the user's row locked.
    public static function consumeCode(User $user, string $code): void
    {
        abort_unless((bool) $user->client_totp_secret, 422, 'Enroll an authenticator first.');
        $step = ClientTotp::step($user->client_totp_secret, $code, $user->client_totp_last_step);
        if ($step !== null) {
            $user->forceFill(['client_totp_last_step' => $step])->save();

            return;
        }

        $codes = $user->client_recovery_codes ?? [];
        foreach ($codes as $index => $hash) {
            if (hash_equals($hash, hash('sha256', $code))) {
                unset($codes[$index]);
                $user->forceFill(['client_recovery_codes' => array_values($codes)])->save();

                return;
            }
        }

        throw ValidationException::withMessages(['code' => 'Code is invalid or already used.']);
    }
}
