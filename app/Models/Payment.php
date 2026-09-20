<?php

namespace App\Models;

use App\Enums\PaymentState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One attempt at paying for an order through the gateway. Money in poisha.
 *
 * @property int $id
 * @property int $order_id
 * @property string $gateway
 * @property string $tran_id
 * @property PaymentState $state
 * @property int $amount
 * @property string $currency
 * @property string|null $val_id
 * @property string|null $bank_tran_id
 * @property string|null $card_type
 * @property string|null $card_issuer
 * @property int|null $amount_received
 * @property string|null $failure_reason
 * @property string|null $gateway_url
 * @property string|null $session_key
 * @property array<string, mixed>|null $payload
 * @property \Illuminate\Support\Carbon|null $initiated_at
 * @property \Illuminate\Support\Carbon|null $validated_at
 * @property string|null $ip_hash
 */
#[Fillable(['order_id', 'gateway', 'tran_id', 'amount', 'currency', 'ip_hash'])]
class Payment extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => PaymentState::class,
            'amount' => 'integer',
            'amount_received' => 'integer',
            'payload' => 'array',
            'initiated_at' => 'datetime',
            'validated_at' => 'datetime',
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
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}
