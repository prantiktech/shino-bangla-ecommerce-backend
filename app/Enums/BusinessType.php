<?php

namespace App\Enums;

/**
 * The legal form of a business applying to buy wholesale.
 */
enum BusinessType: string
{
    case Proprietorship = 'proprietorship';
    case Partnership = 'partnership';
    case LimitedCompany = 'limited_company';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Proprietorship => 'Sole proprietorship',
            self::Partnership => 'Partnership',
            self::LimitedCompany => 'Limited company',
            self::Other => 'Other',
        };
    }
}
