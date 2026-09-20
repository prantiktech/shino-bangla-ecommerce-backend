<?php

namespace App\Enums;

/**
 * Where a review stands with the shop.
 *
 * Nothing a customer writes appears until somebody has read it, so a new
 * review is Pending and invisible. Hiding an approved review is a separate,
 * reversible switch on the row: rejecting says "this was never fit to show",
 * hiding says "take it down for now".
 */
enum ReviewStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /**
     * Whether a review in this state can be shown at all. Being hidden is
     * checked separately.
     */
    public function isPublishable(): bool
    {
        return $this === self::Approved;
    }
}
