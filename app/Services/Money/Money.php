<?php

namespace App\Services\Money;

use InvalidArgumentException;

/**
 * Arithmetic on amounts of money.
 *
 * Every amount in the application is an integer number of poisha (1/100 of a
 * taka), and every rate an integer number of basis points (1/100 of a percent).
 * Integers make totals exact: a float would drift, and an invoice whose lines
 * do not add up to its total is a defect no customer forgives.
 */
final class Money
{
    public const int BASIS_POINTS = 10_000;

    /**
     * A percentage of an amount, rounded half up to the nearest poisha.
     *
     * percentOf(10_000, 1_500) is 15% of ৳100.00, i.e. 1_500 poisha.
     */
    public static function percentOf(int $amount, int $basisPoints): int
    {
        if ($amount < 0 || $basisPoints < 0) {
            throw new InvalidArgumentException('Amounts and rates must not be negative.');
        }

        return intdiv($amount * $basisPoints + intdiv(self::BASIS_POINTS, 2), self::BASIS_POINTS);
    }

    /**
     * Poisha as taka for a person to read, without trailing zeros: 350000 is
     * "3500", 350050 is "3500.5". Currency symbols and thousands separators
     * are the frontend's business; this is for spreadsheets and messages.
     */
    public static function toTaka(?int $poisha): string
    {
        if ($poisha === null) {
            return '';
        }

        return rtrim(rtrim(number_format($poisha / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * Poisha as taka with both decimal places always present: 350000 is
     * "3500.00". This is the form payment gateways expect on the wire, where
     * "3500.5" would be read as an amount in its own right.
     */
    public static function toDecimal(int $poisha): string
    {
        return number_format($poisha / 100, 2, '.', '');
    }

    /**
     * Taka as a gateway reports them ("3500.00") back to poisha.
     *
     * Rounded rather than truncated: a gateway that answers "2359.999999" for
     * ৳2360.00 must not come back a poisha short and fail the amount check.
     */
    public static function fromDecimal(string|float|int $taka): int
    {
        return (int) round(((float) $taka) * 100);
    }

    /**
     * Split a total into parts proportional to the weights, such that the parts
     * add up to the total exactly.
     *
     * Used to spread a cart-wide discount across its lines. Each part is first
     * rounded down; the poisha lost to rounding go to the parts that lost the
     * most (the largest remainder method), earliest first on a tie.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        if ($total < 0) {
            throw new InvalidArgumentException('The total must not be negative.');
        }

        $sum = array_sum($weights);

        if ($weights === [] || $sum <= 0) {
            return array_fill(0, count($weights), 0);
        }

        $parts = [];
        $remainders = [];

        foreach ($weights as $index => $weight) {
            if ($weight < 0) {
                throw new InvalidArgumentException('Weights must not be negative.');
            }

            $parts[$index] = intdiv($total * $weight, $sum);
            $remainders[$index] = ($total * $weight) % $sum;
        }

        $leftOver = $total - array_sum($parts);

        // Stable sort, so equal remainders keep their original order.
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);

        foreach (array_slice($order, 0, $leftOver) as $index) {
            $parts[$index]++;
        }

        return array_values($parts);
    }
}
