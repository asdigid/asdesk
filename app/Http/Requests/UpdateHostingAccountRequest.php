<?php

namespace App\Http\Requests;

use App\Contracts\HostingAccountUpdateProvider;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateHostingAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('contact_email'))) {
            $this->merge(['contact_email' => mb_strtolower(trim($this->input('contact_email')))]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $account = $this->route('hosting_account');
        $root = $account->document_root ?: '/home/'.$account->username.'/public_html';
        $scope = implode('/', array_slice(explode('/', $root), 0, str_starts_with($root, '/home/') ? 3 : 4));
        $segment = '[A-Za-z0-9_-]+(?:\\.[A-Za-z0-9_-]+)*';
        $pattern = '~\\A'.preg_quote($scope, '~').'/'.$segment.'(?:/'.$segment.')*\\z~';

        $rules = [
            'ssh_enabled' => ['sometimes', 'boolean'],
            'contact_name' => ['bail', 'required', 'string', 'max:120', 'not_regex:/[\x00-\x1F]/'],
            'contact_email' => ['bail', 'required', 'string', 'email', 'max:254'],
            'php_ini' => [Rule::excludeIf($this->boolean('php_ini_reset')), 'sometimes', 'nullable', 'array:memory_limit,post_max_size,upload_max_filesize', 'required_array_keys:memory_limit,post_max_size,upload_max_filesize'],
            'php_ini.memory_limit' => [Rule::excludeIf($this->boolean('php_ini_reset')), 'required_with:php_ini', 'integer', 'min:64', 'max:2048', 'gte:php_ini.post_max_size'],
            'php_ini.post_max_size' => [Rule::excludeIf($this->boolean('php_ini_reset')), 'required_with:php_ini', 'integer', 'min:1', 'max:1024', 'gte:php_ini.upload_max_filesize'],
            'php_ini.upload_max_filesize' => [Rule::excludeIf($this->boolean('php_ini_reset')), 'required_with:php_ini', 'integer', 'min:1', 'max:1024'],
            'php_ini_reset' => ['sometimes', 'boolean'],
            'php_version' => ['required', 'string', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'ssl_requested' => ['required', 'boolean'],
            'hosting_package_id' => ['nullable', 'integer', Rule::exists('hosting_packages', 'id')],
            'package_snapshot' => ['prohibited'],
            'php_max_children' => ['prohibited'],
            'request_timeout' => ['prohibited'],
            'open_files' => ['prohibited'],
            'username' => ['prohibited'],
            'primary_domain' => ['prohibited'],
            'document_root' => ['sometimes', 'required', 'string', 'max:512', 'regex:'.$pattern],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
        ];
        foreach (app()->tagged(HostingAccountUpdateProvider::class) as $provider) {
            $rules = array_replace($rules, $provider->rules($account));
        }

        return $rules;
    }
}
