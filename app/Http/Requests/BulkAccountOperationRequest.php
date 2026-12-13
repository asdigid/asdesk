<?php

namespace App\Http\Requests;

class BulkAccountOperationRequest extends BulkAccountSelectionRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'confirmation_token' => ['required', 'string', 'max:16000'],
            'delete_confirmation' => ['required_if:action,delete', 'nullable', 'in:DELETE'],
            'acknowledge' => ['required_if:action,delete', 'accepted_if:action,delete'],
        ]);
    }
}
