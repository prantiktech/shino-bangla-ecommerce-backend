<?php

namespace App\Models;

use App\Enums\RefundState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money sent back to a customer. Amounts in poisha.
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $payment_id
 * @property int $amount
 * @property RefundState $state
 * @property string $reason
 * @property string|null $refund_ref_id
 * @property string|null $gateway_status
 * @property array<string, mixed>|null $payload
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
#[Fillable(['amount', 'reason'])]
class Refund extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => RefundState::class,
            'amount' => 'integer',
            'payload' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * The member of staff who asked for it.
     *
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
