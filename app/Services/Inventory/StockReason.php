<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use Illuminate\Database\Eloquent\Model;

/**
 * How a stock change made as part of something larger - an import, a bulk
 * update - should read in the stock history.
 */
final readonly class StockReason
{
    public function __construct(
        public StockMovementType $type,
        public ?string $note = null,
        public ?Model $reference = null,
    ) {}
}
