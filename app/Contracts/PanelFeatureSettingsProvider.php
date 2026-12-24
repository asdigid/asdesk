<?php

namespace App\Contracts;

interface PanelFeatureSettingsProvider
{
    /**
     * @return array<string, array<string, array{0: string, 1: string}>>
     */
    public function featureSettings(): array;

    /** @return array<string, string> */
    public function workspaceSettings(): array;

    /** @return array<string, string> */
    public function emailTabSettings(): array;

    /** @return array<string, string> */
    public function navigationGroupSettings(): array;
}
