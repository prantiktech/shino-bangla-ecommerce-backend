<?php

namespace App\Enums;

/**
 * Ready-made periods for the accounting page, so the frontend's "Today",
 * "This month" and "This year" buttons need not work dates out themselves.
 */
enum AccountingPreset: string
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case ThisWeek = 'this_week';
    case LastWeek = 'last_week';
    case Last7Days = 'last_7_days';
    case ThisMonth = 'this_month';
    case LastMonth = 'last_month';
    case Last30Days = 'last_30_days';
    case ThisYear = 'this_year';
    case LastYear = 'last_year';
    case AllTime = 'all_time';
}
