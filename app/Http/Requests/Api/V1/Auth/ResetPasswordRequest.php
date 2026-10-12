<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Rules\ContactIdentifier;
use App\Services\Auth\PasswordRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ResetPasswordRequest extends FormRequest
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
            'code' => ['required', 'string', 'digits:6'],
            // Who is resetting is not known until the code is checked, and the
            // answer must not say whether the address is a staff account; the
            // controller applies the staff policy once the code is good.
            'password' => ['required', 'string', 'confirmed', ...PasswordRules::customer()],
        ];
    }
}
