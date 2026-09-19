<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\ApiTestCase;

class PruneUnverifiedAccountsTest extends ApiTestCase
{
    public function test_only_old_unverified_shopper_sign_ups_are_removed(): void
    {
        $abandoned = User::factory()->customer()->unverified()->create(['created_at' => now()->subHours(49)]);
        $recent = User::factory()->customer()->unverified()->create(['created_at' => now()->subHours(2)]);
        $verified = User::factory()->customer()->create(['created_at' => now()->subYear()]);
        $phoneVerified = User::factory()->customer()->withPhone()->create(['created_at' => now()->subYear()]);
        $google = User::factory()->customer()->unverified()->viaGoogle()->create(['created_at' => now()->subYear()]);
        $staff = User::factory()
            ->withRole($this->staffRole('packer'))
            ->unverified()
            ->create(['created_at' => now()->subYear()]);

        $this->assertSame(0, Artisan::call('accounts:prune-unverified'));

        $this->assertModelMissing($abandoned);
        $this->assertModelExists($recent);
        $this->assertModelExists($verified);
        $this->assertModelExists($phoneVerified);
        $this->assertModelExists($google);
        $this->assertModelExists($staff);
    }
}
