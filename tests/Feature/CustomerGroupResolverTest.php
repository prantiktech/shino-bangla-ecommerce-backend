<?php

namespace Tests\Feature;

use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\Pricing\CustomerGroupResolver;
use Tests\ApiTestCase;

class CustomerGroupResolverTest extends ApiTestCase
{
    public function test_guests_and_ordinary_customers_are_priced_as_retail(): void
    {
        $resolver = app(CustomerGroupResolver::class);

        $this->assertSame('retail', $resolver->for(null)->slug);
        $this->assertSame('retail', $resolver->for(User::factory()->customer()->create())->slug);
    }

    public function test_a_group_membership_counts_only_once_approved(): void
    {
        $wholesale = CustomerGroup::query()->create(['name' => 'Wholesale', 'slug' => 'wholesale']);
        $user = User::factory()->customer()->create();
        $user->forceFill(['customer_group_id' => $wholesale->id])->save();

        $resolver = app(CustomerGroupResolver::class);

        $this->assertSame('retail', $resolver->for($user->fresh())->slug);

        $user->forceFill(['customer_group_approved_at' => now()])->save();

        $this->assertSame('wholesale', $resolver->for($user->fresh())->slug);
    }

    public function test_new_accounts_are_retail_accounts(): void
    {
        $user = User::factory()->customer()->create();

        $this->assertSame('retail', $user->account_type->value);
        $this->assertSame('retail', $user->fresh()?->account_type->value);
    }

    public function test_the_default_group_survives_a_cache_that_stores_only_plain_data(): void
    {
        config(['cache.default' => 'database']);

        $this->assertSame('retail', app(CustomerGroupResolver::class)->default()->slug);
        // The second call reads it back out of the database cache.
        $this->assertSame('retail', app(CustomerGroupResolver::class)->default()->slug);
    }
}
