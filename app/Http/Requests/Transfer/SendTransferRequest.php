<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class SendTransferRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'account_number' => ['required', 'digits:10'],
            'bank_code' => ['required', 'string', 'max:20'],
            'account_name' => ['required', 'string', 'max:150'],
            'bank_name' => ['required', 'string', 'max:150'],

            // At most 2 decimal places (kobo) — fixes TXN-02a, where 100.001
            // was accepted and silently rounded. The upper bound is a sanity
            // cap; tier limits are enforced separately in the controller.
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:100', 'max:100000000'],

            'narration' => ['nullable', 'string', 'max:255'],
            'pin' => ['required', 'digits:4'],
        ];
    }
}
