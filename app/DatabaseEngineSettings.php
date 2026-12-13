<?php

namespace App;

use Illuminate\Support\Facades\DB;

final class DatabaseEngineSettings
{
    public const OPTIONAL = ['postgresql' => 'PostgreSQL', 'mongodb' => 'MongoDB'];

    /** @return array<string, string> */
    public static function tabs(): array
    {
        $selection = DB::table('asdig_general_settings_revisions')
            ->whereNotNull('database_engines')->latest('id')->value('database_engines');

        $enabled = $selection === null ? [] : json_decode($selection, true, flags: JSON_THROW_ON_ERROR);

        return ['mysql' => 'MySQL / MariaDB'] + array_intersect_key(self::OPTIONAL, array_flip($enabled));
    }
}
