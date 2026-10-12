<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Rules\ContactIdentifier;
use App\Services\Auth\PasswordRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `login` is an email address or a Bangladeshi mobile number. No token is
     * issued yet: the account must first be verified with the code sent to it.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'login' => ['required', 'string', 'max:255', new ContactIdentifier],
            'password' => ['required', 'string', 'confirmed', ...PasswordRules::customer()],
        ];
    }
}
