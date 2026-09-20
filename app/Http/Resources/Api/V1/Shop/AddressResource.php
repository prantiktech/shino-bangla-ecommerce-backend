<?php

namespace App\Http\Resources\Api\V1\Shop;

use App\Models\Address;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Address
 */
class AddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'name' => $this->name,
            'phone' => $this->phone,
            'division' => $this->whenLoaded('division', fn () => $this->division === null ? null : ['id' => $this->division->id, 'name' => $this->division->name]),
            'district' => $this->whenLoaded('district', fn () => $this->district === null ? null : ['id' => $this->district->id, 'name' => $this->district->name]),
            'division_id' => $this->division_id,
            'district_id' => $this->district_id,
            'area' => $this->area,
            'line1' => $this->line1,
            'line2' => $this->line2,
            'postcode' => $this->postcode,
            'is_default_shipping' => $this->is_default_shipping,
            'is_default_billing' => $this->is_default_billing,
        ];
    }
}
