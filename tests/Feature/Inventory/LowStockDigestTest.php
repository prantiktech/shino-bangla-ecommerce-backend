<?php

namespace Tests\Feature\Inventory;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Product;
use App\Models\User;
use App\Notifications\LowStockDigest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class LowStockDigestTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_stock_staff_and_the_owner_are_told_what_is_running_out(): void
    {
        $stockKeeper = User::factory()->withPermissions(PermissionName::InventoryView)->create();
        $owner = User::factory()->withRole(RoleName::SuperAdmin)->create();
        $shopper = User::factory()->customer()->create();
        $inactive = User::factory()->withPermissions(PermissionName::InventoryView)->inactive()->create();

        $out = Product::factory()->create(['name' => 'CO2 Extinguisher']);
        $out->variants()->update(['stock' => 0]);
        $low = Product::factory()->create();
        $low->variants()->update(['stock' => 2]);
        Product::factory()->create()->variants()->update(['stock' => 100]);

        $this->assertSame(0, Artisan::call('inventory:low-stock-digest'));

        Notification::assertSentTo([$stockKeeper, $owner], LowStockDigest::class, static function (LowStockDigest $digest): bool {
            return $digest->outCount === 1
                && $digest->lowCount === 1
                && $digest->lines[0]['stock'] === 0
                && $digest->lines[0]['name'] === 'CO2 Extinguisher';
        });

        Notification::assertNotSentTo([$shopper, $inactive], LowStockDigest::class);
    }

    public function test_nothing_is_sent_when_stock_is_healthy(): void
    {
        User::factory()->withPermissions(PermissionName::InventoryView)->create();
        Product::factory()->create()->variants()->update(['stock' => 500]);

        $this->assertSame(0, Artisan::call('inventory:low-stock-digest'));

        Notification::assertNothingSent();
    }
}
