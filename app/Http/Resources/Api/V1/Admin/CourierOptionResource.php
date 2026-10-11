<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\CourierAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A courier staff may ship with, as the shipping dialog offers it: no keys,
 * just what to show and which place fields to ask for.
 *
 * @mixin CourierAccount
 */
class CourierOptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'courier' => $this->courier,
            'label' => $this->courier->label(),
            'is_sandbox' => $this->is_sandbox && $this->courier->supportsSandbox(),
            'area_fields' => $this->courier->areaFields(),
        ];
    }
}
