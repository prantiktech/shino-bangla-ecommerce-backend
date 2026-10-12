<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\CourierName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A scan on the shipment screen: the order number the barcode scanner typed,
 * and the courier chosen at the top of the screen - or none, for an order
 * going out by hand.
 *
 * The place fields are only sent on the second try, after the scan answered
 * `needs_area` for a Pathao or RedX parcel; the rest are as for
 * `POST /admin/orders/{id}/shipment`.
 */
class ScanShipmentRequest extends FormRequest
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
            'number' => ['required', 'string', 'max:32'],
            'courier' => ['sometimes', 'nullable', Rule::enum(CourierName::class)],
            'weight_kg' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:50'],
            'cod_amount' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'note' => ['sometimes', 'nullable', 'string', 'max:250'],
            'city_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'zone_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'area_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
