<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A delivery of stock from a supplier. Costs in poisha.
 *
 * @property int $id
 * @property string|null $reference_no
 * @property string|null $supplier_name
 * @property \Illuminate\Support\Carbon $received_on
 * @property string|null $note
 * @property int $total_cost
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $created_at
 */
#[Fillable(['reference_no', 'supplier_name', 'received_on', 'note', 'total_cost', 'user_id'])]
class PurchaseEntry extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_on' => 'date',
            'total_cost' => 'integer',
        ];
    }

    /**
     * @return HasMany<PurchaseEntryItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseEntryItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
