<?php

namespace App\Http\Requests\Api\Public\Landing;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The Future-Ready Insights portfolio request accepts an email address and
 * nothing else — the attachment is always the portfolio configured in Site
 * Settings, so there is no input that could name a file or a path.
 */
class PortfolioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
