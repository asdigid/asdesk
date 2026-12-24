<?php

namespace App;

use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class OutboundMail
{
    public static function settings(): ?\stdClass
    {
        $settings = DB::table('outbound_mail_settings')->find(1);
        if (in_array($settings?->from_name, ['ASDIG Panel', 'ASDIG Desk'], true)) {
            $settings->from_name = 'ASDesk';
        }

        return $settings;
    }

    public static function transport(): ?string
    {
        if ($settings = self::settings()) {
            return $settings->transport;
        }

        $transport = config('mail.mailers.'.config('mail.default').'.transport');

        return in_array($transport, ['smtp', 'sendmail'], true)
            && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) ? $transport : null;
    }

    public static function mailer(): ?Mailer
    {
        $settings = self::settings();
        if (! $settings) {
            return self::transport() ? Mail::mailer(config('mail.default')) : null;
        }

        $config = $settings->transport === 'sendmail'
            ? ['transport' => 'sendmail', 'path' => '/usr/sbin/sendmail -bs -i']
            : [
                'transport' => 'smtp',
                'host' => $settings->host,
                'port' => (int) $settings->port,
                'scheme' => $settings->scheme,
                'username' => $settings->username,
                'password' => $settings->password === null ? null : Crypt::decryptString($settings->password),
                'require_tls' => true,
                'timeout' => 10,
            ];

        $mailer = Mail::build($config);
        $mailer->alwaysFrom($settings->from_address, $settings->from_name);

        return $mailer;
    }
}
