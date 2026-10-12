<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\ContactRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A blocked or trusted phone number or IP address.
 *
 * @mixin ContactRule
 */
class ContactRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'value' => $this->value,
            'rule' => $this->rule,
            'reason' => $this->reason,
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'created_at' => $this->created_at,
        ];
    }
}
