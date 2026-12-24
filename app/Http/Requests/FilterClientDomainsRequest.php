<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterClientDomainsRequest extends FormRequest
{
    public const SORTS = ['name', 'owner', 'kind', 'document_root', 'php_version', 'dns_status', 'ssl_status', 'status'];

    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->is_active && ! $this->user()->is_admin && $this->user()->clientAccounts()->exists();
    }

    public function rules(): array
    {
        return ['availability' => ['nullable', Rule::in(['available', 'missing', 'creating', 'failed'])], 'zone' => ['nullable', 'integer', 'min:1'], 'record_type' => ['nullable', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV', 'NS', 'SOA', 'PTR'])], 'download' => ['nullable', Rule::in(['csv'])], 'workspace' => ['nullable', Rule::in(['domains', 'ssl', 'dns'])], 'tab' => ['nullable', Rule::in(['all', 'domains', 'subdomains', 'aliases', 'redirects', 'autossl', 'custom', 'dns', 'editor', 'zones'])], 'per_page' => ['nullable', 'integer', Rule::in([10, 20, 50])], 'page' => ['nullable', 'integer', 'min:1'], 'q' => ['nullable', 'string', 'max:120'], 'account' => ['nullable', 'integer', 'min:1'], 'kind' => ['nullable', Rule::in(['primary', 'addon', 'subdomain', 'alias', 'observed'])], 'status' => ['nullable', Rule::in(['pending', 'queued', 'provisioning', 'active', 'ssl_pending', 'dns_pending', 'failed', 'observed', 'suspended'])], 'ssl' => ['nullable', Rule::in(['issued', 'pending', 'not_requested', 'not_checked'])], 'sort' => ['nullable', Rule::in(self::SORTS)], 'direction' => ['nullable', Rule::in(['asc', 'desc'])]];
    }
}
