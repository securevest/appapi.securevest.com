<?php

namespace App\Http\Requests\Transfer;

use Illuminate\Foundation\Http\FormRequest;

class SendToUserRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'exists:users,username'],
            'amount' => ['required', 'numeric', 'min:100'],
            'narration' => ['nullable', 'string', 'max:255'],
            'pin' => ['required', 'digits:4'],
        ];
    }
}