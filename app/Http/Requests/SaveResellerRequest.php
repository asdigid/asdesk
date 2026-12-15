<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveResellerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F]/', Rule::unique('resellers', 'name')->ignore($this->route('reseller'))],
            'login_email' => $this->route('reseller') ? ['prohibited'] : ['nullable', 'email', 'max:254'],
            'contact_email' => ['required', 'string', 'email', 'max:254'],
            'hosting_account_id' => [
                'nullable', 'integer',
                Rule::exists('hosting_accounts', 'id'),
                Rule::unique('resellers', 'hosting_account_id')->ignore($this->route('reseller')),
            ],
            'reseller_package_id' => $this->route('reseller') ? ['prohibited'] : ['nullable', 'integer', Rule::exists('reseller_presets', 'id')],
            'customize_limits' => $this->route('reseller') ? ['prohibited'] : ['sometimes', 'boolean'],
            'overselling_override' => $this->route('reseller') ? ['sometimes', 'nullable', 'boolean'] : ['prohibited'],
            'account_limit' => ['sometimes', 'required', 'integer', 'between:0,1000000'],
            'disk_quota_mb' => ['sometimes', 'required', 'integer', 'between:0,2147483647'],
            'bandwidth_limit_gb' => ['sometimes', 'required', 'integer', 'between:0,2147483647'],
            'is_active' => ['required', 'boolean'],
            'hosting_feature_set_id' => ['sometimes', 'nullable', 'integer', Rule::exists('hosting_feature_sets', 'id')],
            'is_admin' => ['prohibited'],
            'user_id' => ['prohibited'],
        ];
    }
}
