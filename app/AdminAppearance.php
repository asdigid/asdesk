<?php

namespace App;

final class AdminAppearance
{
    public const THEMES = ['light', 'dark', 'system'];

    public const LANGUAGES = ['en', 'id'];

    public static function text(string $english): string
    {
        if (app()->getLocale() !== 'id') {
            return $english;
        }

        $key = 'asdig-admin::admin.'.$english;
        $translated = trans($key);

        return is_string($translated) && $translated !== $key ? $translated : $english;
    }
}
