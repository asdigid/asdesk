<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class SupportSettings
{
    public static function inbox(): ?string
    {
        $settings = DB::table('asdig_support_settings')->find(1);

        return $settings ? $settings->inbox : config('asdig-support.inbox');
    }
}
