<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The administrator chooses the starting password and passes it on himself,
     * so there is no confirmation field and no invitation mail. The account is
     * usable immediately, and the holder may change the password afterwards
     * through `PUT /api/v1/auth/password` if they want to.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')->withoutTrashed()],
            'password' => ['required', 'string', Password::defaults()],
            'role' => [
                'required',
                'string',
                Rule::notIn([RoleName::Customer->value]),
                Rule::exists(config('permission.table_names.roles'), 'name')
                    ->where('guard_name', User::permissionGuard())
                    ->whereNull('deleted_at'),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.exists' => 'That role does not exist. Create it first.',
            'role.not_in' => 'The customer role belongs to shoppers and cannot be given to staff.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }
}
