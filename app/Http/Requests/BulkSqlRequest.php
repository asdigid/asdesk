<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class BulkSqlRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function rules(): array
    {
        return ['kind' => ['required_without:token', Rule::in(['databases', 'users'])], 'action' => ['required_without:token', Rule::in(['delete_database', 'delete_user', 'revoke_all'])], 'ids' => ['required_without:token', 'array', 'min:1', 'max:20'], 'ids.*' => ['integer', 'min:1', 'distinct'], 'token' => ['nullable', 'string', 'max:65536'], 'confirmation' => ['nullable', 'string', 'max:16']];
    }
}
