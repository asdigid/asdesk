<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreDnsRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['add', 'edit', 'delete', 'multi_add', 'bulk_delete', 'text_edit', 'restore_preview', 'restore_zone', 'delete_zone'])],
            'source' => ['exclude_unless:action,restore_preview', 'required_without:account_review', 'prohibits:account_review', 'integer', 'min:1'],
            'account_review' => ['exclude_unless:action,restore_preview', 'required_without:source', 'integer', 'min:1'],
            'review' => ['exclude_unless:action,restore_zone', 'required', 'integer', 'min:1'],
            'cleanup' => ['nullable', 'boolean'],
            'revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'record_id' => ['required_if:action,edit,delete', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'name' => ['required_if:action,add,edit', 'nullable', 'string', 'max:254', 'not_regex:/[\x00-\x20\x7f]/'],
            'type' => ['required_if:action,add,edit', 'nullable', Rule::in(['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'CAA', 'SRV'])],
            'ttl' => ['required_if:action,add,edit', 'nullable', 'integer', 'between:60,604800'],
            'value' => ['required_if:action,add,edit', 'nullable', 'string', 'max:8192', 'not_regex:/[\x00-\x08\x0a-\x1f\x7f]/'],
            'records_text' => ['required_if:action,multi_add', 'nullable', 'string', 'max:65536'],
            'zone_text' => ['required_if:action,text_edit', 'nullable', 'string', 'max:524288'],
            'ids' => ['required_if:action,bulk_delete', 'nullable', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'string', 'distinct', 'regex:/\A[a-f0-9]{64}\z/'],
            'acknowledge' => ['accepted_if:action,bulk_delete'],
            'confirmation' => ['required_if:action,delete,bulk_delete,restore_zone,delete_zone', 'nullable', 'string', 'max:254'],
        ];
    }
}
