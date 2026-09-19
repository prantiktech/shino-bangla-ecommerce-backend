<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Every field is optional. Sending `password` resets it outright rather
     * than asking for the current one, because this is an administrator acting
     * on someone else's account, not the holder changing their own.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $staff = $this->route('staff');

        return [
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'email:rfc',
                'max:255',
                Rule::unique('users', 'email')
                    ->ignore($staff instanceof User ? $staff->getKey() : null)
                    ->withoutTrashed(),
            ],
            'password' => ['sometimes', 'required', 'string', Password::defaults()],
            'role' => [
                'sometimes',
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
