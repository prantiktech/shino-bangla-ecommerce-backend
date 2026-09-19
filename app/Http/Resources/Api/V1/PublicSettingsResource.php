<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, string|int|bool|null> $resource
 */
class PublicSettingsResource extends JsonResource
{
    /**
     * @return array<string, string|int|bool|null>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
