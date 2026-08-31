<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\NewAccessToken;

/**
 * The one and only time a plaintext token is returned.
 *
 * Clients must store `token` and send it as `Authorization: Bearer <token>`.
 * It cannot be retrieved again; a lost token is replaced by signing in afresh.
 *
 * @mixin NewAccessToken
 */
class IssuedTokenResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'token' => $this->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $this->accessToken->expires_at?->toAtomString(),
            'abilities' => $this->accessToken->abilities,
        ];
    }
}
