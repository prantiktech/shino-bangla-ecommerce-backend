<?php

namespace App\Models;

use App\Enums\IncompleteOrderStatus;
use App\Enums\OrderSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A cart or Buy Now form that never became an order, kept so staff can ring
 * the customer. A signed-in customer is known by `user_id`; a visitor only by
 * what they typed, of which the mobile number is always there.
 *
 * @property int $id
 * @property OrderSource $source
 * @property IncompleteOrderStatus $status
 * @property string|null $open_key
 * @property int|null $user_id
 * @property string|null $name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $area
 * @property int|null $district_id
 * @property string|null $postcode
 * @property string|null $note
 * @property string|null $admin_note
 * @property int|null $contacted_by
 * @property \Illuminate\Support\Carbon|null $contacted_at
 * @property int|null $order_id
 * @property \Illuminate\Support\Carbon|null $converted_at
 * @property \Illuminate\Support\Carbon|null $last_activity_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class IncompleteOrder extends Model
{
    use SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => IncompleteOrderStatus::Open->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => OrderSource::class,
            'status' => IncompleteOrderStatus::class,
            'contacted_at' => 'datetime',
            'converted_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    /**
     * The key that allows only one open record per customer and source: the
     * account when there is one, otherwise the mobile number.
     */
    public static function openKey(OrderSource $source, ?User $customer, ?string $phone): string
    {
        return $source->value.':'.($customer !== null ? 'user:'.$customer->id : 'phone:'.$phone);
    }

    /**
     * @return HasMany<IncompleteOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(IncompleteOrderItem::class)->orderBy('id');
    }

    /**
     * The customer's account, when they were signed in.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'district_id');
    }

    /**
     * Whoever on the staff last marked it as called.
     *
     * @return BelongsTo<User, $this>
     */
    public function contactedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contacted_by')->withTrashed();
    }

    /**
     * The order it turned into.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * What the products came to, in poisha.
     */
    public function subtotal(): int
    {
        return (int) $this->items->sum('line_total');
    }
}
