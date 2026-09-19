<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Enums\OtpPurpose;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResendOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:255', new ContactIdentifier],
            'purpose' => ['sometimes', 'string', Rule::in([OtpPurpose::Verify->value, OtpPurpose::PasswordReset->value])],
        ];
    }
}
