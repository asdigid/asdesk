<?php

namespace App\Contracts;

use Illuminate\Http\Request;

interface GeneralSettingsExtension
{
    /** @return array<string, array<int, mixed>> */
    public function validationRules(): array;

    /** @param array<string, mixed> $settings */
    public function save(Request $request, array $settings): void;

    public function view(): string;

    /** @return array<string, mixed> */
    public function viewData(): array;
}
