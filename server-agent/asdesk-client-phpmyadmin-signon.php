<?php

declare(strict_types=1);

function get_login_credentials(string $user): array
{
    $token = $_SERVER['HTTP_X_ASDIG_CLIENT_PMA_TOKEN'] ?? '';
    if (! is_string($token) || strlen($token) > 4096 || ! preg_match('/\A[A-Za-z0-9+\/=]+\.[a-f0-9]{64}\z/', $token)) {
        return ['', ''];
    }

    $socket = @stream_socket_client('unix:///run/asdesk-client-pma-sso.sock', timeout: 3);
    if ($socket === false) {
        return ['', ''];
    }

    try {
        stream_set_timeout($socket, 12);
        $request = json_encode(['token' => $token], JSON_THROW_ON_ERROR)."\n";
        if (fwrite($socket, $request) !== strlen($request)) {
            return ['', ''];
        }
        $line = fgets($socket, 4096);
        $result = $line === false ? null : json_decode($line, true);
        if (! is_array($result) || ($result['ok'] ?? null) !== true
            || ! is_string($result['username'] ?? null) || ! is_string($result['password'] ?? null)) {
            return ['', ''];
        }

        return [$result['username'], $result['password']];
    } finally {
        fclose($socket);
    }
}
