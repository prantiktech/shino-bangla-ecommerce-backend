<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Models\User;
use App\Services\Auth\PasswordRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The guard is named explicitly because `auth:sanctum` makes Sanctum the
     * default guard only for the duration of the request, and being explicit
     * keeps this rule correct if that ever changes.
     *
     * An account created through Google has no password yet, so it sets its
     * first one without a current password to confirm.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'current_password' => $this->hasPassword()
                ? ['required', 'string', 'current_password:sanctum']
                : ['prohibited'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', ...PasswordRules::for($this->signedIn())],
        ];
    }

    protected function hasPassword(): bool
    {
        return $this->signedIn()?->password !== null;
    }

    protected function signedIn(): ?User
    {
        $user = $this->user();

        return $user instanceof User ? $user : null;
    }
}
