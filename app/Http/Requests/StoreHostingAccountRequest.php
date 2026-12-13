<?php

namespace App\Http\Requests;

use App\Models\Reseller;
use App\Models\User;
use App\WebsitePhpDefault;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreHostingAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->routeIs('reseller.accounts.store') && $this->user()) {
            return Reseller::forLogin($this->user())->allows('create');
        }

        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('admin.native-recovery.provision') && $this->boolean('automatic_recovery')) {
            $password = Str::password(24);
            $this->merge(['password' => $password, 'password_confirmation' => $password]);
        }

        foreach (['username', 'primary_domain', 'contact_email'] as $key) {
            $value = $this->input($key);

            if (is_string($value)) {
                $this->merge([$key => Str::lower(trim($value))]);
            }
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $username = $this->input('username');
        $accountName = is_string($username) ? preg_quote($username, '~') : '';
        $segment = '[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*';
        $documentRootPattern = '~\A(?:/home|/srv/www|/var/www)/'.$accountName.'/'.$segment.'(?:/'.$segment.')*\z~';

        return [
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
            'password_hash' => ['prohibited'],
            'pending_password_hash' => ['prohibited'],
            'ssh_enabled' => ['sometimes', 'boolean'],
            'scheduled_backup' => ['sometimes', 'boolean'],
            'backup_enabled' => ['sometimes', 'boolean'],
            'reseller_id' => ['nullable', 'integer', Rule::exists('resellers', 'id')],
            'hosting_package_id' => ['nullable', 'integer', Rule::exists('hosting_packages', 'id')->where('is_active', true)],
            'package_snapshot' => ['prohibited'],
            'php_max_children' => ['prohibited'],
            'request_timeout' => ['prohibited'],
            'open_files' => ['prohibited'],
            'contact_name' => ['bail', 'required', 'string', 'max:120'],
            'contact_email' => ['bail', 'required', 'string', 'max:254', 'email'],
            'username' => [
                'bail', 'required', 'string', 'min:3', 'max:16', 'regex:/\A[a-z][a-z0-9_]*\z/',
                Rule::notIn(['root', 'asdesk', 'nginx', 'apache', 'mysql', 'named', 'postfix', 'dovecot', 'vmail', 'mail', 'daemon', 'bin', 'sys', 'sync', 'shutdown', 'halt', 'nobody', 'dbus', 'polkitd', 'rpc', 'sshd', 'chrony', 'systemd', 'ftp', 'operator', 'ntp']),
                Rule::unique('hosting_accounts', 'username'),
            ],
            'primary_domain' => [
                'bail', 'required', 'string', 'max:253',
                'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/',
                Rule::unique('hosting_accounts', 'primary_domain'),
            ],
            'document_root' => ['bail', 'nullable', 'string', 'max:512', 'regex:'.$documentRootPattern],
            'ssl_requested' => ['sometimes', 'boolean'],
            'php_version' => ['bail', 'required', 'string', Rule::in([...WebsitePhpDefault::VERSIONS, 'default'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
            'password_hash' => ['prohibited'],
            'pending_password_hash' => ['prohibited'],
            'ssh_enabled' => ['sometimes', 'boolean'],
            'reseller_id' => ['nullable', 'integer', Rule::exists('resellers', 'id')],
            'document_root.regex' => 'Use an account-specific path under /home/USERNAME/, /srv/www/USERNAME/, or /var/www/USERNAME/ without dot segments or spaces.',
            'username.regex' => 'Use a lowercase letter first, followed by lowercase letters, numbers, or underscores.',
            'username.not_in' => 'This username is reserved for a system service.',
            'primary_domain.regex' => 'Enter a domain such as example.com, without a protocol, path, or trailing dot.',
            'php_version.in' => 'Select the website default or PHP 8.2, 8.3, 8.4, or 8.5.',
        ];
    }
}
