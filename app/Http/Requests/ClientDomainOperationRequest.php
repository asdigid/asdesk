<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClientDomainOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->is_active && ! $this->user()->is_admin && $this->user()->clientAccounts()->exists();
    }

    public function rules(): array
    {
        if (in_array($this->input('action'), ['redirect_read', 'redirect_save'], true)) {
            return [];
        }

        return ['files_confirmation' => ['exclude_unless:delete_scope,website_files_backup_v4', 'required_if:delete_scope,website_files_backup_v4', 'nullable', 'string', Rule::in(['DELETE FILES'])], 'delete_scope' => ['required_if:action,delete', 'nullable', Rule::in(['website_cascade_mail_v3', 'website_files_backup_v4'])], 'ids' => ['sometimes', 'array', 'min:1', 'max:20'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'action' => ['required', Rule::in(['ssl', 'edit_root', 'delete'])], 'document_root' => ['required_if:action,edit_root', 'nullable', 'string', 'max:512'], 'confirmation' => ['required_if:action,delete', 'nullable', 'string', 'max:253'], 'acknowledge' => ['required_if:action,delete', 'boolean']];
    }
}
