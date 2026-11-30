<?php

namespace App\Http\Requests\Kyc;

use Illuminate\Foundation\Http\FormRequest;

class VerifyNinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Customers often paste the NIN with spaces or dashes.
        if (is_string($this->input('nin'))) {
            $this->merge(['nin' => preg_replace('/[\s\-]+/', '', $this->input('nin'))]);
        }
    }

    public function rules(): array
    {
        return [
            'nin' => ['required', 'digits:11'],
        ];
    }

    public function messages(): array
    {
        return [
            'nin.required' => 'Enter your NIN.',
            'nin.digits' => 'Your NIN must be 11 digits.',
        ];
    }
}
