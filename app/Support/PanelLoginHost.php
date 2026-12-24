<?php

namespace App\Support;

use Illuminate\Http\Request;

final class PanelLoginHost
{
    public static function resolve(Request $request): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! is_string($host) || ! preg_match('/\A[a-z0-9]+(?:[.-][a-z0-9]+)*\z/i', $host)) {
            return null;
        }

        $requestHost = $request->getHost();

        return preg_match('/\Amanage\.[a-z0-9]+(?:[.-][a-z0-9]+)*\z/i', $requestHost)
            ? $requestHost
            : $host;
    }
}
