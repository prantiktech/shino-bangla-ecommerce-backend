<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\CourierAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One courier on the settings screen.
 *
 * Secret keys come back only as their last four characters, enough for the
 * owner to tell which key is saved and nothing more. The webhook address and
 * secret are shown in full: they are what the owner pastes into the courier's
 * merchant panel.
 *
 * @mixin CourierAccount
 */
class CourierAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $credentials = [];

        foreach ($this->courier->credentialFields() as $key => $field) {
            $value = $this->resource->credential($key);

            $credentials[] = [
                'key' => $key,
                'label' => $field['label'],
                'is_secret' => $field['secret'],
                'is_set' => $value !== null,
                'preview' => $value === null ? null : ($field['secret'] ? $this->mask($value) : $value),
            ];
        }

        $options = [];

        foreach ($this->courier->optionFields() as $key => $field) {
            $options[] = [
                'key' => $key,
                'label' => $field['label'],
                'is_required' => $field['required'],
                'value' => $this->resource->option($key),
            ];
        }

        return [
            'courier' => $this->courier,
            'label' => $this->courier->label(),
            'is_enabled' => $this->is_enabled,
            'is_sandbox' => $this->is_sandbox,
            'supports_sandbox' => $this->courier->supportsSandbox(),
            'is_configured' => $this->resource->isConfigured(),
            'credentials' => $credentials,
            'options' => $options,
            'webhook' => [
                'url' => route('api.v1.couriers.webhook', ['courier' => $this->courier->value, 'secret' => $this->webhook_secret]),
                'secret' => $this->webhook_secret,
            ],
            'updated_at' => $this->updated_at,
        ];
    }

    protected function mask(string $value): string
    {
        return mb_strlen($value) <= 8 ? '••••' : '••••'.mb_substr($value, -4);
    }
}
