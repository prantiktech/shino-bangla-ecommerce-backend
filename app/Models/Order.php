<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An order: what was bought, at what price, by whom, and where it is now.
 *
 * Everything it needs is copied onto it at the moment it is placed - product
 * names, prices, VAT rates, the delivery address - so later edits to the
 * catalogue or the customer's address book cannot rewrite history. Orders are
 * never deleted.
 *
 * Money is in poisha. A guest order has no `user_id`; `contact_phone` is who
 * placed it, and is how it later joins an account that proves that number.
 *
 * @property int $id
 * @property string $number
 * @property int|null $user_id
 * @property int|null $placed_by
 * @property int|null $handled_by
 * @property \Illuminate\Support\Carbon|null $handled_at
 * @property bool $is_guest
 * @property AccountType $account_type
 * @property int|null $customer_group_id
 * @property string|null $customer_group_name
 * @property string $contact_name
 * @property string $contact_phone
 * @property string|null $contact_email
 * @property OrderStatus $status
 * @property PaymentStatus $payment_status
 * @property PaymentMethod $payment_method
 * @property OrderSource $source
 * @property array<string, mixed> $shipping_address
 * @property array<string, mixed>|null $billing_address
 * @property int|null $shipping_zone_id
 * @property string|null $shipping_zone_name
 * @property int|null $delivery_days_min
 * @property int|null $delivery_days_max
 * @property int $subtotal
 * @property int $discount_total
 * @property string|null $coupon_code
 * @property int $vat_total
 * @property int $shipping_total
 * @property int $shipping_vat
 * @property int $grand_total
 * @property int $amount_paid
 * @property string $currency
 * @property int $weight_grams
 * @property string|null $customer_note
 * @property string|null $idempotency_key
 * @property \Illuminate\Support\Carbon|null $payment_expires_at
 * @property \Illuminate\Support\Carbon|null $stock_released_at
 * @property int|null $district_id
 * @property string|null $ip_address
 * @property string|null $customer_ip
 * @property \Illuminate\Support\Carbon $placed_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 * @property \Illuminate\Support\Carbon|null $delivered_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 */
#[Fillable(['customer_note'])]
class Order extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_guest' => 'boolean',
            'account_type' => AccountType::class,
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'payment_method' => PaymentMethod::class,
            'source' => OrderSource::class,
            'handled_at' => 'datetime',
            'shipping_address' => 'array',
            'billing_address' => 'array',
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'vat_total' => 'integer',
            'shipping_total' => 'integer',
            'shipping_vat' => 'integer',
            'grand_total' => 'integer',
            'amount_paid' => 'integer',
            'weight_grams' => 'integer',
            'payment_expires_at' => 'datetime',
            'stock_released_at' => 'datetime',
            'placed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * What the customer still owes: the total, less what has been paid. Never
     * below nothing.
     */
    public function amountDue(): int
    {
        return max(0, $this->grand_total - $this->amount_paid);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    /**
     * Where this order may go next.
     *
     * The same as its status allows, except on hold: a held order goes back to
     * the step it was held at, or is cancelled - never on to a step it had not
     * reached, which would let hold be used to skip one.
     *
     * @return list<OrderStatus>
     */
    public function allowedNextStatuses(): array
    {
        if ($this->status !== OrderStatus::OnHold) {
            return $this->status->allowedNext();
        }

        $heldAt = $this->history()
            ->reorder('id', 'desc')
            ->where('to_status', OrderStatus::OnHold)
            ->value('from_status');

        $heldAt = $heldAt instanceof OrderStatus ? $heldAt : OrderStatus::tryFrom((string) $heldAt);

        return $heldAt === null ? [OrderStatus::Cancelled] : [$heldAt, OrderStatus::Cancelled];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * The staff member who placed the order for the customer, if one did.
     *
     * @return BelongsTo<User, $this>
     */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by')->withTrashed();
    }

    /**
     * The staff member who last moved the order on or changed its payment.
     *
     * @return BelongsTo<User, $this>
     */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by')->withTrashed();
    }

    /**
     * Every attempt at paying for this order, refused ones included.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /**
     * The parcel booked for this order, if it has gone to a courier.
     *
     * @return HasOne<Shipment, $this>
     */
    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class)->latestOfMany();
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('id');
    }

    /**
     * Orders belonging to this customer, including any they placed as a guest
     * with a number they have since proved is theirs.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeForCustomer(Builder $query, User $customer): void
    {
        $query->where('user_id', $customer->id);
    }

    /**
     * The stock this order is holding, as variant id => quantity.
     *
     * @return array<int, int>
     */
    public function reservedStock(): array
    {
        $reserved = [];

        foreach ($this->items as $item) {
            if ($item->product_variant_id !== null) {
                $reserved[$item->product_variant_id] = ($reserved[$item->product_variant_id] ?? 0) + $item->quantity;
            }
        }

        return $reserved;
    }
}
