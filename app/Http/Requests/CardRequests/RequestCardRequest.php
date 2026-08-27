<?php

namespace App\Http\Requests\CardRequests;

use Illuminate\Foundation\Http\FormRequest;

class RequestCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $type = $this->input('card_type');

        return match ($type) {
            'virtual' => [
                'card_type' => ['required', 'in:virtual'],
                'currency' => ['required', 'in:NGN,USD'],
                'scheme' => ['required', 'in:Verve,Visa'],
                'pin' => ['required', 'digits:4'],
            ],
            'physical' => [
                'card_type' => ['required', 'in:physical'],
                'currency' => ['required', 'in:NGN'],
                'scheme' => ['required', 'in:Verve'],
                'delivery_address' => ['required', 'string', 'max:255'],
                'delivery_city' => ['required', 'string', 'max:100'],
                'delivery_state' => ['required', 'string', 'max:100'],
                'pin' => ['required', 'digits:4'],
            ],
            default => ['card_type' => ['required', 'in:virtual,physical']],
        };
    }
}