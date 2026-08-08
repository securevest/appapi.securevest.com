<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class VerifyLoginOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'exists:users,email'],
            'code' => ['required', 'string', 'size:6'],

            'device_id' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'in:ios,android,web'],
            'device_model' => ['required', 'string', 'max:255'],
            'os_version' => ['required', 'string', 'max:100'],
            'app_version' => ['required', 'string', 'max:50'],
            'push_token' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'device_id.required' => 'Device information is required to log in.',
            'platform.required' => 'Device information is required to log in.',
            'device_model.required' => 'Device information is required to log in.',
            'os_version.required' => 'Device information is required to log in.',
            'app_version.required' => 'Device information is required to log in.',
        ];
    }
}