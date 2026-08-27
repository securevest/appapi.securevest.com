<?php

namespace App\Http\Requests\Bills;

use Illuminate\Foundation\Http\FormRequest;

class PayBillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $type = $this->input('type');

        return match ($type) {
            'airtime' => [
                'type' => ['required', 'in:airtime'],
                'provider' => ['required', 'string'],
                'recipient' => ['required', 'string', 'digits:11'],
                'amount' => ['required', 'numeric', 'min:50'],
                'pin' => ['required', 'digits:4'],
                'save_beneficiary' => ['boolean'],
            ],
            'data' => [
                'type' => ['required', 'in:data'],
                'provider' => ['required', 'string'],
                'recipient' => ['required', 'string', 'digits:11'],
                'plan_name' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:1'],
                'pin' => ['required', 'digits:4'],
                'save_beneficiary' => ['boolean'],
            ],
            'electricity' => [
                'type' => ['required', 'in:electricity'],
                'provider' => ['required', 'string'],
                'recipient' => ['required', 'string', 'min:10'],
                'meter_type' => ['required', 'in:prepaid,postpaid'],
                'amount' => ['required', 'numeric', 'min:500'],
                'pin' => ['required', 'digits:4'],
            ],
            'cable' => [
                'type' => ['required', 'in:cable'],
                'provider' => ['required', 'string'],
                'recipient' => ['required', 'string', 'min:10'],
                'plan_name' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:100'],
                'pin' => ['required', 'digits:4'],
            ],
            default => ['type' => ['required', 'in:airtime,data,electricity,cable']],
        };
    }
}