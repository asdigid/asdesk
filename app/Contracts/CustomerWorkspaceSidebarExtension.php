<?php

namespace App\Contracts;

use App\Models\User;
use Illuminate\Http\Request;

interface CustomerWorkspaceSidebarExtension
{
    public function workspaceKey(): string;

    public function pathPrefix(): string;

    public function logoutRouteName(): string;

    public function matchesRequest(Request $request): bool;

    public function supports(string $workspaceRole): bool;

    public function workspaceName(): string;

    public function productLabel(): string;

    public function homeRoute(): string;

    public function sidebarView(): string;

    public function clientLinkView(): string;

    public function displayName(User $user): string;

    public function assetsView(): ?string;
}
