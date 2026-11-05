<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class SendToUserRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:50', 'exists:users,username'],

            // At most 2 decimal places (kobo) — fixes TXN-02a. Tier limits
            // are enforced separately in the controller.
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:100', 'max:100000000'],

            'narration' => ['nullable', 'string', 'max:255'],
            'pin' => ['required', 'digits:4'],
        ];
    }
}
