<?php

namespace App\Http\Requests\Kyc;

use App\Models\KycAddressSubmission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VerifyAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['address_line', 'city', 'state'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim((string) preg_replace('/\s+/', ' ', $this->input($field)))]);
            }
        }
    }

    public function rules(): array
    {
        $text = "regex:/^[\\pL\\pN][\\pL\\pN .,'\\/#\\-()]*$/u";

        return [
            'address_line' => ['required', 'string', 'min:5', 'max:255', $text],
            'city' => ['required', 'string', 'min:2', 'max:100', $text],
            'state' => ['required', 'string', Rule::in(config('kyc.states'))],
            'document_type' => ['required', Rule::in(array_keys(KycAddressSubmission::DOCUMENT_TYPES))],
            'document_date' => [
                'required',
                'date_format:Y-m-d',
                'before_or_equal:today',
                'after_or_equal:-' . (int) config('kyc.address_document_max_age_months', 3) . ' months',
            ],
            'document' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'mimetypes:image/jpeg,image/png,application/pdf',
                'max:' . (int) config('kyc.address_document_max_kb', 5120),
            ],
        ];
    }

    public function messages(): array
    {
        $months = (int) config('kyc.address_document_max_age_months', 3);
        $mb = round((int) config('kyc.address_document_max_kb', 5120) / 1024);

        return [
            'address_line.regex' => 'Enter your address using letters, numbers and normal punctuation.',
            'city.regex' => 'Enter a valid city or town.',
            'state.in' => 'Choose your state.',
            'document_type.in' => 'Choose the type of document.',
            'document_date.after_or_equal' => "The document must be dated within the last {$months} months.",
            'document_date.before_or_equal' => 'The document date cannot be in the future.',
            'document.mimes' => 'Upload a photo (JPG or PNG) or a PDF.',
            'document.mimetypes' => 'Upload a photo (JPG or PNG) or a PDF.',
            'document.max' => "The document must be {$mb}MB or smaller.",
        ];
    }
}
