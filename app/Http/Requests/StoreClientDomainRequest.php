<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClientDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->is_active && ! $this->user()->is_admin && $this->user()->clientAccounts()->exists();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['kind' => $this->input('kind') ?? 'subdomain']);
        if (is_string($this->input('document_root'))) {
            $this->merge(['document_root' => trim($this->input('document_root'))]);
        }
        foreach (['domain_name', 'parent_domain'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtolower(trim($this->input($field)))]);
            }
        }
        if (is_string($this->input('label'))) {
            $this->merge(['label' => strtolower(trim($this->input('label')))]);
        }
    }

    public function rules(): array
    {
        return [
            'hosting_account_id' => ['required', 'integer', Rule::in($this->user()->clientAccounts()->pluck('id')->all())],
            'kind' => ['required', Rule::in(['addon', 'subdomain', 'alias'])],
            'domain_name' => ['required_if:kind,addon,alias', 'nullable', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/', 'not_regex:/\.(?:localhost|local|internal|test|invalid)\z/'],
            'parent_domain' => ['required_if:kind,alias', 'nullable', 'string', 'max:253'],
            'label' => ['required_if:kind,subdomain', 'nullable', 'string', 'max:63', 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/'],
            'ssl_requested' => ['required_unless:kind,alias', 'boolean'],
            'document_root' => ['prohibited_if:kind,alias', 'nullable', 'string', 'max:512'],
            'php_version' => ['prohibited'],
            'name' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
