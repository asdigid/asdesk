<?php

namespace App\Http\Controllers;

use App\OutboundMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class OutboundMailController extends Controller
{
    public function save(Request $request): RedirectResponse
    {
        $settings = $request->validate([
            'transport' => ['required', 'in:sendmail,smtp'],
            'from_address' => ['required', 'email', 'max:254'],
            'from_name' => ['required', 'string', 'max:120', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'host' => ['exclude_unless:transport,smtp', 'required', 'string', 'max:253', 'regex:/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/i'],
            'port' => ['exclude_unless:transport,smtp', 'required', 'integer', 'between:1,65535'],
            'scheme' => ['exclude_unless:transport,smtp', 'required', 'in:smtp,smtps'],
            'username' => ['exclude_unless:transport,smtp', 'nullable', 'string', 'max:254'],
            'password' => ['exclude_unless:transport,smtp', 'nullable', 'string', 'max:1024'],
        ]);

        $settings += array_fill_keys(['host', 'port', 'scheme', 'username', 'password'], null);
        $password = $settings['password'];
        $settings['password'] = null;

        if ($settings['username'] !== null) {
            $previous = OutboundMail::settings();
            if ($password !== null) {
                $settings['password'] = Crypt::encryptString($password);
            } elseif ($previous && $previous->host === $settings['host']
                && (int) $previous->port === (int) $settings['port']
                && $previous->scheme === $settings['scheme'] && $previous->username === $settings['username']) {
                $settings['password'] = $previous->password;
            }
            if ($settings['password'] === null) {
                throw ValidationException::withMessages(['password' => 'Enter the SMTP password for this relay and username.']);
            }
        } elseif ($password !== null) {
            throw ValidationException::withMessages(['username' => 'Enter the username for this SMTP password.']);
        }

        DB::table('outbound_mail_settings')->upsert([
            ['id' => 1, ...$settings, 'saved_by' => $request->user()->id, 'updated_at' => now()],
        ], ['id']);

        return $this->settingsPage()->with('outbound_mail_status', 'Outbound mail settings saved.');
    }

    public function test(Request $request): RedirectResponse
    {
        $input = $request->validate(['recipient' => ['required', 'email', 'max:254']]);

        try {
            $sent = OutboundMail::mailer()?->raw('This is a test message from ASDesk.', function (Message $mail) use ($input): void {
                $mail->to($input['recipient'])->subject('ASDesk outbound mail test');
            });
        } catch (Throwable) {
            $sent = null;
        }

        if ($sent === null) {
            return $this->settingsPage()->withErrors(['recipient' => 'Test delivery could not be confirmed. Check the saved transport settings and mail logs.']);
        }

        return $this->settingsPage()->with('outbound_mail_status', 'The mail transport accepted the test message. Check the recipient inbox.');
    }

    private function settingsPage(): RedirectResponse
    {
        return to_route('admin.asdig-settings.index', ['section' => 'outbound-mail']);
    }
}
