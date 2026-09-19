<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Models\OptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOptionTypeRequest extends FormRequest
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
            'name' => [
                'required', 'string', 'max:64',
                Rule::unique('option_types', 'name')
                    ->ignore($this->route('optionType') instanceof OptionType ? $this->route('optionType')->getKey() : null)
                    ->withoutTrashed(),
            ],
        ];
    }
}
