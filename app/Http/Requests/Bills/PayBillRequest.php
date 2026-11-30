<?php

namespace App\Http\Requests\Bills;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The app never sends a price for data or cable: only which plan.
 *
 *   airtime      provider, recipient (phone), amount
 *   data         provider, recipient (phone), bundle_id   (from GET bills/data-plans)
 *   electricity  provider, recipient (meter), meter_type, amount
 *   cable        provider, recipient (smart card), plan_id (from GET bills/catalog)
 *
 * Every type: pin. Airtime and data: save_beneficiary (optional).
 */
class PayBillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $phone = ['required', 'string', 'regex:/^0[789][01]\d{8}$/'];
        $pin = ['required', 'digits:4'];

        return match ($this->input('type')) {
            'airtime' => [
                'type' => ['required', 'in:airtime'],
                'provider' => ['required', 'string', 'max:50'],
                'recipient' => $phone,
                'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1'],
                'pin' => $pin,
                'save_beneficiary' => ['sometimes', 'boolean'],
            ],
            'data' => [
                'type' => ['required', 'in:data'],
                'provider' => ['required', 'string', 'max:50'],
                'recipient' => $phone,
                'bundle_id' => ['required', 'integer', 'min:1'],
                'pin' => $pin,
                'save_beneficiary' => ['sometimes', 'boolean'],
            ],
            'electricity' => [
                'type' => ['required', 'in:electricity'],
                'provider' => ['required', 'string', 'max:50'],
                'recipient' => ['required', 'string', 'regex:/^\d{6,20}$/'],
                'meter_type' => ['required', 'in:prepaid,postpaid'],
                'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1'],
                'pin' => $pin,
            ],
            'cable' => [
                'type' => ['required', 'in:cable'],
                'provider' => ['required', 'string', 'max:50'],
                'recipient' => ['required', 'string', 'regex:/^\d{6,20}$/'],
                'plan_id' => ['required', 'integer', 'min:1'],
                'pin' => $pin,
            ],
            default => ['type' => ['required', 'in:airtime,data,electricity,cable']],
        };
    }

    public function messages(): array
    {
        return [
            'recipient.regex' => 'Enter a valid number.',
        ];
    }
}
