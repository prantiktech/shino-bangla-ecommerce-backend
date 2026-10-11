<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Narrowing a courier's place list.
 *
 * Pathao: nothing for its cities, `city_id` for that city's zones, `zone_id`
 * for that zone's areas. RedX: `q` searches its areas by name, post code or
 * district. Steadfast has no list.
 */
class CourierAreasRequest extends FormRequest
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
            'city_id' => ['sometimes', 'integer', 'min:1'],
            'zone_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
