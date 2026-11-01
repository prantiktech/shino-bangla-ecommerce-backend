<?php

namespace App\Listeners;

use App\Events\OrderPlaced;
use App\Services\IncompleteOrders\IncompleteOrderService;

/**
 * The customer has ordered after all: their unfinished cart or Buy Now form
 * is no longer somebody to ring, but a sale, linked to the order it became.
 */
class CloseIncompleteOrders
{
    public function __construct(protected IncompleteOrderService $service) {}

    public function placed(OrderPlaced $event): void
    {
        $this->service->convert($event->order);
    }
}
