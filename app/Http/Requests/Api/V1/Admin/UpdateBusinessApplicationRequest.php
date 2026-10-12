<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\BusinessApplicationStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Recording where staff have got to with an application: its status, an
 * internal note (never shown to the applicant), or both. An empty note
 * clears it.
 */
class UpdateBusinessApplicationRequest extends FormRequest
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
            'status' => ['sometimes', Rule::enum(BusinessApplicationStatus::class)],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
