<?php

namespace App\Http\Requests\Savings;

use Illuminate\Foundation\Http\FormRequest;

class CreateSavingsPlanRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        $type = $this->input('type');

        $pinRule = ['pin' => ['required', 'digits:4']];

        return match ($type) {
            'fixed' => [
                ...$pinRule,
                'type' => ['required', 'in:fixed'],
                'title' => ['required', 'string', 'max:100'],
                'principal_amount' => ['required', 'numeric', 'min:5000'],
                'tenure_days' => ['required', 'integer', 'min:7', 'max:1000'],
                'auto_renew' => ['boolean'],
                'disable_interest' => ['boolean'],
            ],
            'target' => [
                ...$pinRule,
                'type' => ['required', 'in:target'],
                'title' => ['required', 'string', 'max:100'],
                'category' => ['nullable', 'string', 'max:50'],
                'target_amount' => ['required', 'numeric', 'min:1000'],
                'frequency' => ['required', 'in:daily,weekly,monthly'],
                'start_date' => ['required', 'date'],
                'target_date' => ['required', 'date', 'after:start_date'],
                'custom_deduction_time' => ['boolean'],
                'deduction_time' => ['nullable', 'date_format:H:i'],
            ],
            'flexi' => [
                ...$pinRule,
                'type' => ['required', 'in:flexi'],
                'title' => ['required', 'string', 'max:100'],
                'starting_amount' => ['required', 'numeric', 'min:100'],
                'auto_save_enabled' => ['boolean'],
                'auto_save_amount' => ['required', 'numeric', 'min:100', 'required_if:auto_save_enabled,true'],
                'auto_save_frequency' => ['nullable', 'in:daily,weekly,monthly', 'required_if:auto_save_enabled,true'],
                'halal_option' => ['boolean'],
            ],
            default => ['type' => ['required', 'in:fixed,target,flexi']],
        };
    }
}