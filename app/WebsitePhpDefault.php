<?php

namespace App;

use Illuminate\Support\Facades\DB;

final class WebsitePhpDefault
{
    public const VERSIONS = ['8.2', '8.3', '8.4', '8.5'];

    public static function version(): string
    {
        return DB::table('asdig_website_php_defaults')->where('id', 1)->value('version') ?? '8.4';
    }

    public static function availableVersions(): array
    {
        $raw = DB::table('server_settings_states')->where('id', 1)->value('facts');
        $facts = $raw ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : [];
        $available = [];

        foreach ($facts['php']['versions'] ?? [] as $runtime) {
            if (($runtime['installed'] ?? false) && ($runtime['active'] ?? false)) {
                $available[] = $runtime['id'] ?? null;
            }
        }

        return array_values(array_intersect(self::VERSIONS, $available));
    }
}
