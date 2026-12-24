<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreAccountCredentialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'password' => ['nullable', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
            'ssh_enabled' => ['required', 'boolean'],
            'password_hash' => ['prohibited'],
            'pending_password_hash' => ['prohibited'],
            'username' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
