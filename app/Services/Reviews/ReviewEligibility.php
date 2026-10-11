<?php

namespace App\Services\Reviews;

use App\Enums\OrderStatus;
use App\Enums\ProductStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Who may review what.
 *
 * Any registered customer may review any product on sale, whether or not
 * they bought it (owner's decision, 2026-10-11) - once per product, so one
 * person cannot move an average by reviewing the same thing five times.
 * Every review still waits for staff to approve it.
 *
 * Delivered orders are still used for one thing: reminding a customer what
 * they bought and have not reviewed yet.
 */
class ReviewEligibility
{
    /**
     * The product, if it can be reviewed at all: on sale, not a draft and
     * not hidden.
     */
    public function productOnSale(int $productId): ?Product
    {
        return Product::query()
            ->whereKey($productId)
            ->where('status', ProductStatus::Active)
            ->first();
    }

    /**
     * The customer's own live review of a product, if they have written one.
     */
    public function existing(User $customer, int $productId): ?Review
    {
        return Review::query()
            ->where('user_id', $customer->id)
            ->where('product_id', $productId)
            ->first();
    }

    /**
     * Delivered purchases this customer has not reviewed yet, one line per
     * product, newest first - the "rate what you bought" prompt.
     *
     * @return Collection<int, OrderItem>
     */
    public function pendingFor(User $customer): Collection
    {
        return OrderItem::query()
            ->whereIn('order_id', $this->deliveredOrderIds($customer))
            ->whereNotNull('product_id')
            ->whereNot($this->alreadyReviewedBy($customer))
            ->with(['order:id,number,delivered_at', 'product:id,name,slug'])
            ->orderByDesc('id')
            ->get()
            ->unique('product_id')
            ->values();
    }

    /**
     * Order lines whose product this customer has already reviewed.
     *
     * @return Closure(Builder<OrderItem>): void
     */
    protected function alreadyReviewedBy(User $customer): Closure
    {
        return static function (Builder $query) use ($customer): void {
            $query->whereExists(
                static fn (QueryBuilder $exists) => $exists
                    ->select(DB::raw(1))
                    ->from('reviews')
                    ->where('reviews.user_id', $customer->id)
                    ->whereColumn('reviews.product_id', 'order_items.product_id')
                    ->whereNull('reviews.deleted_at'),
            );
        };
    }

    /**
     * The customer's orders that have actually arrived.
     *
     * @return Builder<Order>
     */
    protected function deliveredOrderIds(User $customer): Builder
    {
        return Order::query()
            ->forCustomer($customer)
            ->where('status', OrderStatus::Delivered)
            ->select('id');
    }
}
