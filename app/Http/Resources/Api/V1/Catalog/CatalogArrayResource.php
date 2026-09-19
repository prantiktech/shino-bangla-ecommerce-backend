<?php

namespace App\Http\Resources\Api\V1\Catalog;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Storefront data that is assembled and cached as plain arrays - the
 * category tree, brands, product pages - passed through unchanged.
 *
 * @property array<array-key, mixed> $resource
 */
class CatalogArrayResource extends JsonResource
{
    /**
     * @return array<array-key, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
