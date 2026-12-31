<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DomainBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function rules(): array
    {
        return ['files_confirmation' => ['exclude_unless:delete_scope,website_files_backup_v4', Rule::requiredIf(fn (): bool => ! $this->routeIs('admin.domains.bulk-preview') && $this->input('delete_scope') === 'website_files_backup_v4'), 'nullable', 'string', Rule::in(['DELETE FILES'])], 'delete_scope' => ['required_if:action,delete', 'nullable', Rule::in(['website_cascade_mail_v3', 'website_files_backup_v4'])], 'ids' => ['required', 'array', 'min:1', 'max:50'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'action' => ['required', Rule::in(['ssl', 'delete'])], 'confirmation_token' => ['nullable', 'string', 'max:60000'], 'confirmation' => ['nullable', 'string', 'max:6'], 'acknowledge' => ['sometimes', 'boolean']];
    }
}
