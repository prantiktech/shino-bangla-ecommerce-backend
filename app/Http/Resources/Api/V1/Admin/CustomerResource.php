<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\Shop\AddressResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer in the back office. Never their password hash, their tokens or
 * their Google id.
 *
 * @mixin User
 */
class CustomerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'is_active' => $this->is_active,
            'email_verified' => $this->email_verified_at !== null,
            'phone_verified' => $this->phone_verified_at !== null,
            'account_type' => $this->account_type,
            'group' => $this->whenLoaded('customerGroup', fn () => $this->customerGroup?->name),
            // Present only on the list and detail screens, which join them
            // in; asking for them anywhere else would throw under strict
            // attribute checking rather than quietly returning null.
            'orders_count' => $this->statistic('orders_count'),
            'spent' => $this->statistic('spent'),
            'last_order_at' => $this->statistic('last_order_at'),
            'addresses' => AddressResource::collection($this->whenLoaded('addresses')),
            'last_login_at' => $this->last_login_at,
            'created_at' => $this->created_at,
        ];
    }

    /**
     * A figure joined onto the query, or nothing when this response was not
     * built from that query.
     */
    protected function statistic(string $key): mixed
    {
        return $this->when(
            array_key_exists($key, $this->resource->getAttributes()),
            fn (): mixed => $this->resource->getAttributes()[$key],
        );
    }
}
