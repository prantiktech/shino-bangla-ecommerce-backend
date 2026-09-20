<?php

namespace App\Console\Commands;

use App\Enums\PermissionName;
use App\Enums\ProductStatus;
use App\Enums\RoleName;
use App\Enums\SettingKey;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Notifications\LowStockDigest;
use App\Services\Settings\SettingsRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Emails staff who can see the inventory a list of variants that are out of
 * stock or running low. Sends nothing when all is well.
 */
#[Signature('inventory:low-stock-digest')]
#[Description('Email stock staff the variants that are out of stock or running low')]
class SendLowStockDigest extends Command
{
    protected const int MAX_LINES = 50;

    public function handle(SettingsRepository $settings): int
    {
        $threshold = $settings->integer(SettingKey::LowStockThreshold);

        $low = ProductVariant::query()
            ->where('is_active', true)
            ->whereIn('product_id', Product::query()->where('status', ProductStatus::Active)->select('id'))
            ->whereRaw('stock <= coalesce(low_stock_threshold, ?)', [$threshold])
            ->with('product:id,name')
            ->orderBy('stock')
            ->get(['id', 'product_id', 'sku', 'stock']);

        if ($low->isEmpty()) {
            $this->components->info('Nothing is running low.');

            return self::SUCCESS;
        }

        $recipients = User::permission(PermissionName::InventoryView->value)->get()
            ->merge(User::role(RoleName::SuperAdmin->value)->get())
            ->unique('id')
            ->filter(static fn (User $user): bool => $user->is_active && $user->email !== null && $user->email_verified_at !== null);

        $out = $low->where('stock', '<=', 0)->count();

        Notification::send($recipients, new LowStockDigest(
            array_values($low->take(self::MAX_LINES)->map(static fn (ProductVariant $variant): array => [
                'sku' => $variant->sku,
                'name' => $variant->product->name ?? '',
                'stock' => $variant->stock,
            ])->all()),
            $low->count() - $out,
            $out,
        ));

        $this->components->info("Sent to {$recipients->count()} staff: {$out} out, ".($low->count() - $out).' low.');

        return self::SUCCESS;
    }
}
