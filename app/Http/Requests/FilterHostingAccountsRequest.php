<?php

namespace App\Http\Requests;

use App\Contracts\HostingAccountFilterProvider;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FilterHostingAccountsRequest extends FormRequest
{
    private const SORT_COLUMNS = ['id' => 'id', 'username' => 'username', 'domain' => 'primary_domain', 'package' => 'package_snapshot->name', 'php' => 'php_version', 'ssh' => 'ssh_enabled', 'ssl' => 'ssl_status', 'status' => 'status'];

    public function authorize(): bool
    {
        if ($this->user() === null) {
            return false;
        }

        if (Gate::allows('accessAdmin', User::class)) {
            return true;
        }

        foreach (app()->tagged(HostingAccountFilterProvider::class) as $provider) {
            if ($provider->authorizes($this)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = [
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 20, 25, 50])],
            'sort' => ['nullable', Rule::in(array_keys(self::SORT_COLUMNS))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['pending', 'provisioning', 'active', 'ssl_pending', 'suspended', 'failed'])],
            'php' => ['nullable', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'ssh' => ['nullable', Rule::in(['enabled', 'disabled'])],
            'ssl' => ['nullable', Rule::in(['issued', 'pending', 'not_requested'])],
            'package' => ['nullable', 'string', 'regex:/\A(?:none|[1-9][0-9]{0,17})\z/'],
        ];
        foreach (app()->tagged(HostingAccountFilterProvider::class) as $provider) {
            $rules = array_replace($rules, $provider->rules($this));
        }

        return $rules;
    }

    public function ordered(Builder $query): Builder
    {
        $sort = $this->validated('sort') ?? 'id';
        $direction = $this->validated('direction') ?? ($sort === 'id' ? 'desc' : 'asc');
        $query->orderBy(self::SORT_COLUMNS[$sort], $direction);
        if ($sort !== 'id') {
            $query->orderBy('id', 'desc');
        }

        return $query;
    }

    public function filter(Builder $query): Builder
    {
        if ($this->filled('q')) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $this->validated('q')).'%';
            $query->where(function (Builder $search) use ($pattern): void {
                foreach (['username', 'primary_domain', 'contact_name', 'contact_email'] as $column) {
                    $search->orWhereRaw($column." LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }
        foreach (['status' => 'status', 'php' => 'php_version'] as $filter => $column) {
            if ($this->filled($filter)) {
                $query->where($column, $this->validated($filter));
            }
        }
        foreach (['package' => 'hosting_package_id'] as $filter => $column) {
            if ($this->filled($filter)) {
                if ($this->validated($filter) === 'none') {
                    $query->whereNull($column);
                } else {
                    $query->where($column, (int) $this->validated($filter));
                }
            }
        }
        if ($this->filled('ssh')) {
            $query->where('ssh_enabled', $this->validated('ssh') === 'enabled');
        }
        if ($this->validated('ssl') === 'issued') {
            $query->where('ssl_status', 'issued')->where('ssl_requested', true);
        } elseif ($this->validated('ssl') === 'pending') {
            $query->where('ssl_requested', true)->where(function (Builder $ssl): void {
                $ssl->whereNull('ssl_status')->orWhere('ssl_status', '!=', 'issued');
            });
        } elseif ($this->validated('ssl') === 'not_requested') {
            $query->where('ssl_requested', false);
        }

        foreach (app()->tagged(HostingAccountFilterProvider::class) as $provider) {
            $query = $provider->filter($this, $query);
        }

        return $query;
    }
}
