<?php

namespace App\Contracts;

use Illuminate\Http\Request;

interface WorkspaceAppearanceExtension
{
    public function updateRouteName(Request $request): ?string;
}
