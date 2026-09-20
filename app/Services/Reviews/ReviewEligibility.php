<?php

namespace App\Services\Reviews;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Who may review what.
 *
 * Only a customer who actually received the thing can say what it is like, so
 * a review needs a delivered order containing that product - and one review
 * per product per order, so a person who buys the same item twice may review
 * it twice, but cannot review one purchase five times.
 */
class ReviewEligibility
{
    /**
     * The order lines this customer could still write a review for.
     *
     * @return Collection<int, OrderItem>
     */
    public function pendingFor(User $customer): Collection
    {
        return OrderItem::query()
            ->whereIn('order_id', $this->deliveredOrderIds($customer))
            ->whereNotNull('product_id')
            ->whereNot($this->alreadyReviewed())
            ->with(['order:id,number,delivered_at', 'product:id,name,slug'])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Whether this customer may review this product against this order.
     */
    public function allows(User $customer, int $productId, int $orderId): bool
    {
        return $this->lineFor($customer, $productId, $orderId) !== null;
    }

    /**
     * The delivered line being reviewed, or null when there is not one.
     */
    public function lineFor(User $customer, int $productId, int $orderId): ?OrderItem
    {
        return OrderItem::query()
            ->where('order_id', $orderId)
            ->where('product_id', $productId)
            ->whereIn('order_id', $this->deliveredOrderIds($customer))
            // Reviewing the same purchase twice is not a second opinion, and
            // the unique index would refuse it anyway.
            ->whereNot($this->alreadyReviewed())
            ->first();
    }

    /**
     * Order lines whose product has already been reviewed against that order.
     *
     * @return Closure(Builder<OrderItem>): void
     */
    protected function alreadyReviewed(): Closure
    {
        return static function (Builder $query): void {
            $query->whereExists(
                static fn (QueryBuilder $exists) => $exists
                    ->select(DB::raw(1))
                    ->from('reviews')
                    ->whereColumn('reviews.order_id', 'order_items.order_id')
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
