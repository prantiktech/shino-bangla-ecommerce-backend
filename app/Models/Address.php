<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A delivery or billing address in a customer's address book.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $label
 * @property string $name
 * @property string $phone
 * @property int|null $division_id
 * @property int|null $district_id
 * @property string|null $area
 * @property string $line1
 * @property string|null $line2
 * @property string|null $postcode
 * @property bool $is_default_shipping
 * @property bool $is_default_billing
 */
#[Fillable([
    'label', 'name', 'phone', 'division_id', 'district_id', 'area', 'line1', 'line2', 'postcode',
    'is_default_shipping', 'is_default_billing',
])]
class Address extends Model
{
    use SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default_shipping' => false,
        'is_default_billing' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default_shipping' => 'boolean',
            'is_default_billing' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'division_id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'district_id');
    }

    /**
     * The address as one block of text, for an order's copy of it.
     *
     * @return array<string, string|null>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->name,
            'phone' => $this->phone,
            'line1' => $this->line1,
            'line2' => $this->line2,
            'area' => $this->area,
            'district' => $this->district?->name,
            'division' => $this->division?->name,
            'postcode' => $this->postcode,
        ];
    }
}
