<?php

namespace App\Http\Requests;

use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreDomainOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->routeIs('reseller.domains.operations') && $this->user()) {
            return Reseller::forLogin($this->user())->allows('create');
        }

        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function rules(): array
    {
        return ['files_confirmation' => ['exclude_unless:delete_scope,website_files_backup_v3', 'required_if:delete_scope,website_files_backup_v3', 'nullable', 'string', Rule::in(['DELETE FILES'])], 'delete_scope' => ['required_if:action,delete', 'nullable', Rule::in($this->routeIs('reseller.domains.operations') ? ['website_keep_files_v2', 'website_keep_files_remove_empty_mail_v1'] : ['website_keep_files_v2', 'website_files_backup_v3'])], 'action' => ['required', Rule::in(['ssl', 'edit_root', 'delete'])], 'document_root' => ['required_if:action,edit_root', 'nullable', 'string', 'max:512'], 'confirmation' => ['required_if:action,delete', 'nullable', 'string', 'max:253'], 'acknowledge' => ['required_if:action,delete', 'boolean', 'accepted_if:action,delete']];
    }
}
