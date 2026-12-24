<?php

namespace App\Contracts;

interface PanelFeatureProvider
{
    /** @return array<string, bool> */
    public function features(?object $settings): array;
}
