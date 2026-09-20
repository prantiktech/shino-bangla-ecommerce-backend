<?php

namespace App\Services\Orders;

use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Order numbers a person can read out over the phone: the date, then five
 * characters.
 *
 * Deliberately not the row id: a sequential number tells a competitor how
 * many orders the shop takes, and lets anyone guess the next one.
 */
class OrderNumbers
{
    /** No I, O, 0 or 1: they are misread and mistyped. */
    protected const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function next(): string
    {
        do {
            $number = now()->format('ymd').'-'.$this->suffix();
        } while (Order::query()->where('number', $number)->exists());

        return $number;
    }

    protected function suffix(): string
    {
        $suffix = '';

        for ($i = 0; $i < 5; $i++) {
            $suffix .= Str::substr(self::ALPHABET, random_int(0, Str::length(self::ALPHABET) - 1), 1);
        }

        return $suffix;
    }
}
