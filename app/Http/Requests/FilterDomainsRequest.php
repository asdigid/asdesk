<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FilterDomainsRequest extends FormRequest
{
    public const SORTS = ['name', 'owner', 'kind', 'document_root', 'php_version', 'dns_status', 'ssl_status', 'status'];

    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function rules(): array
    {
        return ['per_page' => ['nullable', 'integer', Rule::in([10, 20, 50, 100])], 'q' => ['nullable', 'string', 'max:120'], 'account' => ['nullable', 'integer', 'min:1'], 'kind' => ['nullable', Rule::in(['primary', 'addon', 'subdomain', 'alias', 'observed'])], 'status' => ['nullable', Rule::in(['pending', 'queued', 'provisioning', 'active', 'ssl_pending', 'dns_pending', 'failed', 'observed', 'suspended'])], 'ssl' => ['nullable', Rule::in(['issued', 'pending', 'not_requested', 'not_checked'])], 'sort' => ['nullable', Rule::in(self::SORTS)], 'direction' => ['nullable', Rule::in(['asc', 'desc'])]];
    }
}
