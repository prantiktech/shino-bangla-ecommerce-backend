<?php

namespace App\Services\Couriers;

use App\Models\Order;

/**
 * What staff asked to send: the order, how heavy it is, how much the courier
 * should collect (in poisha), a note for the rider, and - for couriers that
 * need it - the place picked from the courier's own list.
 */
final readonly class ParcelRequest
{
    /**
     * @param  array<string, int|string>  $area
     */
    public function __construct(
        public Order $order,
        public int $weightGrams,
        public int $codAmount,
        public ?string $note,
        public array $area = [],
    ) {}
}
