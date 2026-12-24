<?php

namespace App\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

interface HostingAccountFilterProvider
{
    public function authorizes(FormRequest $request): bool;

    /** @return array<string, array<int, mixed>> */
    public function rules(FormRequest $request): array;

    public function filter(FormRequest $request, Builder $query): Builder;
}
