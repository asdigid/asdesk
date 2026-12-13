<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreAccountOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('repairs') && is_array($repairs = $this->input('repairs'))) {
            $this->merge(['action' => in_array('ownership_review', $repairs, true) ? 'ownership_review' : 'fix_permissions']);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['suspend', 'resume', 'ssl', 'delete', 'backup', 'fix_permissions', 'ownership_review', 'repair_ownership'])],
            'repairs' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:2'],
            'repairs.*' => ['required', 'string', 'distinct', Rule::in(['fix_permissions', 'ownership_review'])],
            'confirmation' => [
                'required_if:action,delete', 'nullable', 'string', 'max:16',
                Rule::when($this->input('action') === 'delete', [Rule::in(['DELETE'])]),
            ],
            'delete_scope' => ['required_if:action,delete', 'nullable', Rule::in(['account_owned_resources_v1'])],
            'ownership_mode' => ['sometimes', 'required', 'in:reassign', 'prohibited_unless:action,ownership_review', 'prohibits:repairs'],
            'ownership_review_id' => ['required_if:action,repair_ownership', 'nullable', 'integer', 'min:1'],
            'acknowledge' => ['accepted_if:action,delete,fix_permissions,ownership_review,repair_ownership'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'delete_scope.required_if' => 'Reopen Delete Account and review the backup and owned-resource deletion scope.',
            'delete_scope.in' => 'Reopen Delete Account and review the current deletion scope.',
            'confirmation.in' => 'Type DELETE to confirm deletion.',
            'acknowledge.accepted_if' => 'Confirm that you understand the selected account operation.',
        ];
    }
}
