<?php

namespace App\Services\Pricing;

use App\Models\CustomerGroup;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Decides which customer group a shopper is priced as.
 *
 * Guests, and anyone whose group membership has not been approved, get the
 * default group. Approval is what will later separate a business that merely
 * signed up from one an administrator has vetted.
 */
class CustomerGroupResolver
{
    public function for(?User $user): CustomerGroup
    {
        if ($user !== null
            && $user->customer_group_id !== null
            && $user->customer_group_approved_at !== null
        ) {
            $group = $user->customerGroup;

            if ($group instanceof CustomerGroup) {
                return $group;
            }
        }

        return $this->default();
    }

    /**
     * The group everyone is in unless approved into another. Created by the
     * migration, so its absence is a broken install rather than a state to
     * recover from.
     *
     * Only the attributes are cached, never the model: the cache refuses to
     * unserialise objects (`cache.serializable_classes` is false), which
     * stops a tampered cache entry from instantiating arbitrary classes.
     */
    public function default(): CustomerGroup
    {
        /** @var array<string, mixed> $attributes */
        $attributes = Cache::rememberForever('customer-groups:default', static function (): array {
            $group = CustomerGroup::query()->where('is_default', true)->first()
                ?? throw new RuntimeException('No default customer group exists. Run the migrations.');

            return $group->getAttributes();
        });

        return (new CustomerGroup)->newFromBuilder($attributes);
    }
}
