<?php

namespace App\Http\Requests;

use App\Models\User;
use App\WebsitePhpDefault;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class BulkAccountSelectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ($this->routeIs('reseller.accounts.bulk', 'reseller.accounts.bulk-preview') || Gate::allows('accessAdmin', User::class));
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['ids' => ['required', 'array', 'min:1', 'max:50'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'php_version' => ['exclude_unless:action,php-default', 'nullable', 'string', Rule::in(WebsitePhpDefault::VERSIONS)], 'action' => ['required', Rule::in($this->routeIs('reseller.accounts.*') ? ['suspend', 'resume', 'ssl'] : ['suspend', 'resume', 'ssl', 'delete', 'php-default'])]];
    }
}
