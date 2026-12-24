<?php

namespace App\Contracts;

interface AnnouncementAudienceProvider
{
    public function key(): string;

    public function label(): string;

    /** @return list<string> */
    public function recipients(): array;
}
