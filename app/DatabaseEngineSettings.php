<?php

namespace App;

use App\Contracts\DatabaseEngineProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DatabaseEngineSettings
{
    /** @return array<string, string> */
    public static function available(): array
    {
        $engines = [];
        foreach (app()->tagged(DatabaseEngineProvider::class) as $provider) {
            $engines[$provider->key()] = $provider->label();
        }

        return $engines;
    }

    public static function provider(string $engine): ?DatabaseEngineProvider
    {
        foreach (app()->tagged(DatabaseEngineProvider::class) as $provider) {
            if ($provider->key() === $engine) {
                return $provider;
            }
        }

        return null;
    }

    public static function providerForServerOperation(string $operation): ?DatabaseEngineProvider
    {
        foreach (app()->tagged(DatabaseEngineProvider::class) as $provider) {
            if (in_array($operation, $provider->serverOperations(), true)) {
                return $provider;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    public static function tabs(): array
    {
        $engines = ['mysql' => 'MySQL / MariaDB'];
        if (! Schema::hasColumn('asdig_general_settings_revisions', 'database_engines')) {
            return $engines;
        }

        $enabled = DB::table('asdig_general_settings_revisions')->latest('id')->value('database_engines');
        $enabled = is_string($enabled) ? json_decode($enabled, true) : [];
        if (! is_array($enabled)) {
            return $engines;
        }

        foreach (self::available() as $key => $label) {
            if (in_array($key, $enabled, true)) {
                $engines[$key] = $label;
            }
        }

        return $engines;
    }
}
