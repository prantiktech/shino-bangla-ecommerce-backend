<?php

namespace App\Http\Resources\Api\V1\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Every store setting, keyed by name, with defaults filled in. Money is in
 * poisha and rates in basis points.
 *
 * @property array<string, string|int|bool|null> $resource
 */
class SettingsResource extends JsonResource
{
    /**
     * @return array<string, string|int|bool|null>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
