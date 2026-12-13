<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreSqlOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['create_database', 'create_user', 'password', 'grant', 'change_access', 'revoke', 'revoke_all', 'backup_database', 'delete_database', 'delete_user'])],
            'hosting_account_id' => ['required', 'integer', 'min:1'],
            'existing_sql_user' => ['nullable', 'string', 'max:32'],
            'creation_mode' => ['required_if:action,create_database', 'nullable', Rule::in(['with_user', 'database_only'])],
            'suffix' => ['required_if:action,create_database,create_user', 'nullable', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
            'database' => ['required_if:action,grant,change_access,revoke,backup_database,delete_database', 'nullable', 'string', 'max:64'],
            'sql_user' => ['required_if:action,password,grant,change_access,revoke,revoke_all,delete_user', 'nullable', 'string', 'max:32'],
            'role' => ['required_if:action,grant,change_access', 'nullable', Rule::in(['read_only', 'read_write', 'full'])],
            'password' => [Rule::requiredIf(fn () => in_array($this->input('action'), ['create_user', 'password'], true) || ($this->input('action') === 'create_database' && $this->input('creation_mode', 'with_user') === 'with_user')), 'nullable', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1f\x7f]/'],
            'confirmation' => ['required_if:action,delete_database,delete_user', 'nullable', 'string', 'max:64'],
        ];
    }
}
