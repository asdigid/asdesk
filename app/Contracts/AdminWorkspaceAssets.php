<?php

namespace App\Contracts;

interface AdminWorkspaceAssets
{
    public function workspaceKey(): string;

    public function view(): string;
}
