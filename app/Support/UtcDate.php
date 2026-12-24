<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;

final class UtcDate
{
    public static function parse(DateTimeInterface|string|int|null $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return is_int($value)
                ? CarbonImmutable::createFromTimestampUTC($value)
                : CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    public static function format(DateTimeInterface|string|int|null $value, string $fallback = 'Not collected'): string
    {
        return self::parse($value)?->format('Y-m-d H:i \U\T\C') ?? $fallback;
    }
}
