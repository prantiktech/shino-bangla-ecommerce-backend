<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Money sent back, and how far the gateway has got with it. Amounts in poisha.
 *
 * @mixin Refund
 */
class RefundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'state' => $this->state,
            'reason' => $this->reason,
            'refund_ref_id' => $this->refund_ref_id,
            'gateway_status' => $this->gateway_status,
            'requested_by' => $this->whenLoaded('requestedBy', fn () => $this->requestedBy?->name),
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
        ];
    }
}
