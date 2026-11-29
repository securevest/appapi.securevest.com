<?php

namespace App\Http\Requests\Kyc;

use Illuminate\Foundation\Http\FormRequest;

class VerifyBvnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $name = ['required', 'string', 'min:2', 'max:60', "regex:/^[\\pL][\\pL '\\-]*$/u"];

        return [
            'bvn' => ['required', 'digits:11'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before_or_equal:-18 years'],
            'first_name' => $name,
            'last_name' => $name,
        ];
    }

    public function messages(): array
    {
        return [
            'bvn.digits' => 'Your BVN must be 11 digits.',
            'date_of_birth.date_format' => 'Enter your date of birth as YYYY-MM-DD.',
            'date_of_birth.before_or_equal' => 'You must be 18 or older to use SecureVest.',
            'first_name.regex' => 'Enter your first name as it appears on your BVN.',
            'last_name.regex' => 'Enter your last name as it appears on your BVN.',
        ];
    }
}