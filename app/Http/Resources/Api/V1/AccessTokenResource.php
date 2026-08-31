<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A token the user currently holds. The token value itself is never included -
 * only its hash is stored, and it is shown exactly once, at issue time.
 *
 * @mixin PersonalAccessToken
 */
class AccessTokenResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'abilities' => $this->abilities,
            'is_current' => $this->id === $request->user()?->currentAccessToken()?->getKey(),
            'last_used_at' => $this->last_used_at?->toAtomString(),
            'expires_at' => $this->expires_at?->toAtomString(),
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
