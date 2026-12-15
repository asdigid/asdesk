<?php

namespace App\Http\Requests;

use App\Models\HostingPackage;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveHostingPackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user() && $this->routeIs('reseller.accounts.packages.*')) {
            $reseller = Reseller::forLogin($this->user());
            $package = $this->routeIs('reseller.accounts.packages.update') ? $this->resellerPackage() : null;
            abort_if($package && (int) $package->owner_reseller_id !== $reseller->id, 404);

            return $reseller->allows('package_management');
        }

        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    public function resellerPackage(): HostingPackage
    {
        $id = filter_var($this->query('edit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($id, 404);

        return HostingPackage::query()->findOrFail($id);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:80', Rule::unique('hosting_packages', 'name')->ignore($this->routeIs('reseller.accounts.packages.update') ? $this->resellerPackage() : $this->route('hosting_package'))],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['required', 'boolean'],
            'disk_space_mb' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'bandwidth_gb' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'domains_limit' => ['required', 'integer', 'min:0', 'max:100000'],
            'databases_limit' => ['required', 'integer', 'min:0', 'max:100000'],
            'mailboxes_limit' => ['required', 'integer', 'min:0', 'max:100000'],
            'ftp_accounts_limit' => ['required', 'integer', 'min:0', 'max:100000'],
            'process_limit' => ['required', 'integer', 'between:1,4096'],
            'php_max_children' => ['required', 'integer', 'between:1,16', 'lte:process_limit'],
            'request_timeout' => ['required', 'integer', 'between:10,600'],
            'open_files' => ['required', 'integer', 'between:256,65536'],
            'backup_enabled' => ['required', 'boolean'],
            'shell_access' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'php_max_children.lte' => 'PHP workers must not exceed the configured total process limit.',
            'process_limit.between' => 'Total processes must be between 1 and 4096; 0 is not allowed.',
            'php_max_children.between' => 'PHP workers must be between 1 and 16.',
            'request_timeout.between' => 'PHP request timeout must be between 10 and 600 seconds.',
            'open_files.between' => 'Open files per PHP worker must be between 256 and 65536.',
        ];
    }
}
