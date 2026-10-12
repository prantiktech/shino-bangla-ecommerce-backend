<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\FraudCheckAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One fraud-check service on the settings screen.
 *
 * The address comes back in full. Secret keys come back only as their last
 * four characters, enough for the owner to tell which key is saved and
 * nothing more.
 *
 * @mixin FraudCheckAccount
 */
class FraudProviderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $credentials = [];

        foreach ($this->provider->credentialFields() as $key => $field) {
            $value = $this->resource->credential($key);

            $credentials[] = [
                'key' => $key,
                'label' => $field['label'],
                'is_secret' => $field['secret'],
                'is_set' => $value !== null,
                'preview' => $value === null ? null : ($field['secret'] ? $this->mask($value) : $value),
                'default' => $field['default'],
            ];
        }

        return [
            'provider' => $this->provider,
            'label' => $this->provider->label(),
            'is_enabled' => $this->is_enabled,
            'is_configured' => $this->resource->isConfigured(),
            'credentials' => $credentials,
            'updated_at' => $this->updated_at,
        ];
    }

    protected function mask(string $value): string
    {
        return mb_strlen($value) <= 8 ? '••••' : '••••'.mb_substr($value, -4);
    }
}
