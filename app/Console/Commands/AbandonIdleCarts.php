<?php

namespace App\Console\Commands;

use App\Enums\CartStatus;
use App\Models\Cart;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Marks visitor carts nobody has changed in a while as abandoned.
 *
 * A visitor's cart is held only by the token in their browser, so one left
 * behind would otherwise stay usable for ever. Once abandoned the token stops
 * working: the frontend gets `CART_TOKEN_INVALID`, forgets it, and the next
 * item added starts a fresh cart.
 *
 * A signed-in customer's cart is never touched - it belongs to their account.
 * Nothing is deleted: the carts and their items stay in the database.
 */
#[Signature('carts:abandon-idle')]
#[Description('Mark visitor carts left untouched for too long as abandoned')]
class AbandonIdleCarts extends Command
{
    public function handle(): int
    {
        $days = max(1, (int) config('security.visitor_cart_ttl_days'));
        $cutoff = now()->subDays($days);

        $abandoned = Cart::query()
            ->where('status', CartStatus::Active)
            ->whereNull('user_id')
            ->where(static function (Builder $idle) use ($cutoff): void {
                $idle->where('last_activity_at', '<', $cutoff)
                    ->orWhere(static fn (Builder $never) => $never->whereNull('last_activity_at')->where('created_at', '<', $cutoff));
            })
            ->update(['status' => CartStatus::Abandoned, 'updated_at' => now()]);

        $this->components->info("Marked {$abandoned} visitor cart(s) idle for more than {$days} days as abandoned.");

        return self::SUCCESS;
    }
}
