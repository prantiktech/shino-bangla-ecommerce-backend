<?php

namespace App\Enums;

/**
 * The files a business application carries. B2B requests carry attachments
 * (an item list, a drawing, photos); applications from the old wholesale form
 * carried a trade licence and both sides of the national ID card.
 */
enum BusinessDocumentType: string
{
    case TradeLicense = 'trade_license';
    case NidFront = 'nid_front';
    case NidBack = 'nid_back';
    case Attachment = 'attachment';

    public function label(): string
    {
        return match ($this) {
            self::TradeLicense => 'Trade licence',
            self::NidFront => 'NID (front)',
            self::NidBack => 'NID (back)',
            self::Attachment => 'Attachment',
        };
    }
}
