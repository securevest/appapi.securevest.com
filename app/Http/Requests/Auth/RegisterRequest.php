<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'username' => ['required', 'string', 'min:3', 'max:30', 'alpha_dash', 'unique:users,username'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],

            // Device info is now mandatory — every registration must be tied
            // to an identifiable device.
            'device_id' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'in:ios,android,web'],
            'device_model' => ['required', 'string', 'max:255'],
            'os_version' => ['required', 'string', 'max:100'],
            'app_version' => ['required', 'string', 'max:50'],
            'push_token' => ['nullable', 'string', 'max:500'], // push token can still be absent (e.g. permission denied)
            'referral_code' => ['nullable', 'string', 'exists:users,referral_code'],
        ];
    }

    public function messages(): array
    {
        return [
            'device_id.required' => 'Device information is required to create an account.',
            'platform.required' => 'Device information is required to create an account.',
            'device_model.required' => 'Device information is required to create an account.',
            'os_version.required' => 'Device information is required to create an account.',
            'app_version.required' => 'Device information is required to create an account.',
        ];
    }
}