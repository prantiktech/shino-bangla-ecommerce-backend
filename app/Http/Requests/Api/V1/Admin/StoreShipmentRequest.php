<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\CourierName;
use App\Models\Order;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Sending a packed order to a courier.
 *
 * `weight_kg` defaults to the order's own weight (or half a kilo), and
 * `cod_amount` - poisha, what the rider collects - to the whole order unless
 * it is already paid. Pathao needs `city_id` and `zone_id` (and takes
 * `area_id`); RedX needs `area_id`. All of them come from
 * `GET /admin/couriers/{courier}/areas`.
 */
class StoreShipmentRequest extends FormRequest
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
        $order = $this->route('order');
        $total = $order instanceof Order ? $order->grand_total : 0;

        return [
            'courier' => ['required', Rule::enum(CourierName::class)],
            'weight_kg' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:50'],
            'cod_amount' => ['sometimes', 'nullable', 'integer', 'min:0', "max:{$total}"],
            'note' => ['sometimes', 'nullable', 'string', 'max:250'],
            'city_id' => ['required_if:courier,'.CourierName::Pathao->value, 'nullable', 'integer', 'min:1'],
            'zone_id' => ['required_if:courier,'.CourierName::Pathao->value, 'nullable', 'integer', 'min:1'],
            'area_id' => ['required_if:courier,'.CourierName::Redx->value, 'nullable', 'integer', 'min:1'],
        ];
    }
}
