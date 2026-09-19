<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Both fields are optional, so the role editor can save a rename and a
     * permission change independently.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $role = $this->route('role');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'min:1',
                'max:125',
                Rule::notIn(RoleName::values()),
                Rule::unique(config('permission.table_names.roles'), 'name')
                    ->where('guard_name', User::permissionGuard())
                    ->ignore($role instanceof Role ? $role->getKey() : null)
                    ->withoutTrashed(),
            ],
            'permissions' => ['sometimes', 'present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(PermissionName::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.not_in' => 'That name is reserved by the application. Choose another.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }
}
