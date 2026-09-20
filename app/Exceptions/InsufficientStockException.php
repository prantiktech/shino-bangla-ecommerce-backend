<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a change would take a variant's stock below zero - an order for
 * more than is left, or an adjustment removing more than is there.
 *
 * `$available` maps each variant id that fell short to the stock it has, so
 * the caller can show "only 3 left" or trim a cart.
 */
class InsufficientStockException extends ApiException
{
    /**
     * @param  array<int, int>  $available  variant id => stock on hand
     */
    public function __construct(public readonly array $available)
    {
        parent::__construct(
            'There is not enough stock for this.',
            ErrorCode::InsufficientStock,
            Response::HTTP_CONFLICT,
        );
    }

    /**
     * One entry per variant that fell short, keyed `stock.{variant id}`.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        $errors = [];

        foreach ($this->available as $variantId => $stock) {
            $errors["stock.{$variantId}"] = [$stock > 0 ? "Only {$stock} left." : 'Out of stock.'];
        }

        return $errors;
    }
}
