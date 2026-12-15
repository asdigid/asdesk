<?php

namespace App\Http\Requests;

use App\Models\HostingFeatureSet;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveHostingFeatureSetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('accessAdmin', User::class);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80', Rule::unique('hosting_feature_sets', 'name')->ignore($this->route('hosting_feature_set'))],
            'capabilities' => ['sometimes', 'array', 'list', 'max:'.count(HostingFeatureSet::CAPABILITIES)],
            'capabilities.*' => ['required', 'string', 'distinct', Rule::in(array_keys(HostingFeatureSet::CAPABILITIES))],
        ];
    }
}
