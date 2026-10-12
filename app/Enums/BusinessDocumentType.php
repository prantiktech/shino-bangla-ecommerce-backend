<?php

namespace App\Enums;

/**
 * The papers a business application carries. A trade licence may run to
 * several pages; each side of the national ID card is one file.
 */
enum BusinessDocumentType: string
{
    case TradeLicense = 'trade_license';
    case NidFront = 'nid_front';
    case NidBack = 'nid_back';

    public function label(): string
    {
        return match ($this) {
            self::TradeLicense => 'Trade licence',
            self::NidFront => 'NID (front)',
            self::NidBack => 'NID (back)',
        };
    }
}
