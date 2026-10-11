<?php

namespace App\Http\Resources\Api\V1\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry in a courier's own list - a city, zone, area or pickup store - as
 * the courier described it, reduced to an `id` and a `name` and whatever else
 * helps pick it.
 *
 * @property array<string, mixed> $resource
 */
class CourierLookupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
