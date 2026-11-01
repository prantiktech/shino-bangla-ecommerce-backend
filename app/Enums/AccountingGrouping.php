<?php

namespace App\Enums;

/**
 * How the accounting timeline buckets its points.
 */
enum AccountingGrouping: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /**
     * The longest period, in days, this grouping may cover - past that a
     * chart has more points than anybody can read.
     */
    public function maxDays(): int
    {
        return match ($this) {
            self::Day => 366,
            self::Week => 366 * 3,
            self::Month => 366 * 10,
            self::Year => 366 * 50,
        };
    }
}
