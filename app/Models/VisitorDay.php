<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One visitor, on one day.
 *
 * `visitor_hash` is an HMAC of the address, the user agent and the date. It
 * cannot be read back into an address, and because the date is part of it, the
 * same person on two days produces two unrelated hashes - so the shop can
 * count visitors without being able to follow one.
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $date
 * @property string $visitor_hash
 * @property int $views
 */
class VisitorDay extends Model
{
    public const null UPDATED_AT = null;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['date' => 'date', 'views' => 'integer'];
    }
}
