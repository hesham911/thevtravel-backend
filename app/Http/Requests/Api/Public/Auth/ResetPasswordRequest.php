<?php

namespace App\Http\Requests\Api\Public\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ResetPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'reset_token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'confirmed', 'min:8'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.required' => __('otp.validation.email_required'),
            'email.email' => __('otp.validation.email_email'),
            'reset_token.required' => __('otp.validation.reset_token_required'),
            'password.required' => __('otp.validation.password_required'),
            'password.confirmed' => __('otp.validation.password_confirmed'),
            'password.min' => __('otp.validation.password_min', ['min' => 8]),
        ];
    }
}
