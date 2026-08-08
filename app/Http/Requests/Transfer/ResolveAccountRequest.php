<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class ResolveAccountRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'account_number' => ['required', 'digits:10'],
            'bank_code' => ['required', 'string'],
        ];
    }
}