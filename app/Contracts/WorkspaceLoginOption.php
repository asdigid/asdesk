<?php

namespace App\Contracts;

interface WorkspaceLoginOption
{
    public function workspaceKey(): string;

    public function isAvailable(): bool;

    public function routeName(): string;

    public function label(): string;

    public function description(): string;
}
