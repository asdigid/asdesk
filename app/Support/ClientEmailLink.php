<?php

namespace App\Support;

use App\Models\HostingAccount;
use App\Models\Reseller;
use App\Models\User;
use App\OutboundMail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ClientEmailLink
{
    private const CHALLENGE = 'client_email_link';

    public function send(Request $request, User $user, LinuxClientLogin $linuxLogin): string
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'current_password' => ['required', 'string', 'max:1024'],
        ]);
        $account = $this->account($user);
        $authenticated = $linuxLogin->authenticate($account->username, $data['current_password']);
        if (! $user->is($authenticated)) {
            throw ValidationException::withMessages(['current_password' => 'The hosting password is incorrect.']);
        }

        $mailer = OutboundMail::mailer();
        if ($mailer === null) {
            throw ValidationException::withMessages(['email' => 'Email delivery is unavailable. Ask your administrator to configure outbound mail.']);
        }

        $email = mb_strtolower(trim($data['email']));
        $code = (string) random_int(100000, 999999);
        $request->session()->forget(self::CHALLENGE);

        try {
            $sent = $mailer->raw("Your ASDesk email-linking code is {$code}. Enter it in Client Settings within 10 minutes.", fn ($message) => $message
                ->to($email)->subject('Verify your ASDesk login email'));
        } catch (\Exception $error) {
            report($error);
            $sent = null;
        }

        if ($sent === null) {
            throw ValidationException::withMessages(['email' => 'Could not send the verification code. Try again later.']);
        }

        $request->session()->put(self::CHALLENGE, [
            'user' => $user->id,
            'account' => $account->id,
            'email' => $email,
            'code' => Hash::make($code),
            'expires' => now()->addMinutes(10)->timestamp,
            'attempts' => 0,
        ]);

        return 'Verification code sent. Enter it below with your panel password.';
    }

    public function confirm(Request $request, User $user): string
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'digits:6'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $account = $this->account($user);
        $challenge = $request->session()->pull(self::CHALLENGE);
        if (! is_array($challenge) || $challenge['user'] !== $user->id || $challenge['account'] !== $account->id
            || $challenge['expires'] <= now()->timestamp || $challenge['attempts'] >= 5) {
            throw ValidationException::withMessages(['code' => 'Request a new verification code.']);
        }

        $challenge['attempts']++;
        $request->session()->put(self::CHALLENGE, $challenge);
        if (! Hash::check($data['code'], $challenge['code'])) {
            throw ValidationException::withMessages(['code' => 'The verification code is incorrect.']);
        }

        $password = $data['password'];
        if (strlen($password) > 72 || str_contains($password, "\0")) {
            throw ValidationException::withMessages(['password' => 'Use a password of up to 72 bytes without null characters.']);
        }

        try {
            DB::transaction(function () use ($account, $challenge, $password, $request, $user): void {
                $current = $this->account($user, lock: true);
                abort_unless($current->is($account), 403);
                $login = User::query()->where('email', $challenge['email'])->lockForUpdate()->first();
                if ($login !== null && (! $login->is_active || $login->is_admin || $login->linux_hosting_account_id !== null
                    || ! Hash::check($password, $login->password))) {
                    throw ValidationException::withMessages(['password' => 'That email and password cannot be used for this panel login.']);
                }

                if (Reseller::query()->where('hosting_account_id', $current->id)->where('is_active', true)
                    ->whereNotNull('login_user_id')->when($login, fn ($query) => $query->where('login_user_id', '!=', $login->id))->exists()) {
                    throw ValidationException::withMessages(['email' => 'This hosting account already has reseller access. Ask your administrator to review the link.']);
                }

                if ($login === null) {
                    $request->validate(['password' => ['required', 'string', 'min:12', 'confirmed']]);
                    $login = User::query()->forceCreate([
                        'email' => $challenge['email'],
                        'name' => $current->contact_name ?: $current->username,
                        'email_verified_at' => now(),
                        'password' => $password,
                        'is_active' => true,
                        'is_admin' => false,
                    ]);
                }

                $current->loginUser()->associate($login);
                $current->save();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'That email login was just created. Enter its panel password and try again.']);
        }

        $request->session()->forget(self::CHALLENGE);

        return 'Hosting account linked. Sign in with the verified email and panel password to access your linked accounts.';
    }

    private function account(User $user, bool $lock = false): HostingAccount
    {
        abort_unless($user->linux_hosting_account_id !== null, 403);
        $account = $user->clientAccounts()->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_if($account->login_user_id !== null, 409, 'This hosting account already has a linked email login.');

        return $account;
    }
}
