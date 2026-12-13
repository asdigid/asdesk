<?php

namespace App\Support;

final class ServerFileTotp
{
    public static function key(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($secret) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $key = '';
        foreach (str_split($bits, 5) as $chunk) {
            $key .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }

        return $key;
    }

    public static function code(string $secret, int $step): string
    {
        $digest = hash_hmac('sha1', pack('J', $step), $secret, true);
        $offset = ord($digest[19]) & 15;
        $number = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;

        return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function match(string $secret, string $code, int $time, int $last): ?int
    {
        if (! preg_match('/\A[0-9]{6}\z/', $code)) {
            return null;
        }

        $step = intdiv($time, 30);
        foreach ([$step, $step - 1, $step + 1] as $candidate) {
            if ($candidate > $last && hash_equals(self::code($secret, $candidate), $code)) {
                return $candidate;
            }
        }

        return null;
    }
}
