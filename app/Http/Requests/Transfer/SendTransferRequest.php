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
            'bank_code' => ['required', 'string'],
            'account_name' => ['required', 'string'],
            'bank_name' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:100'],
            'narration' => ['nullable', 'string', 'max:255'],
            'pin' => ['required', 'digits:4'],
        ];
    }
}