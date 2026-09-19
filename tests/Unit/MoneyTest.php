<?php

namespace Tests\Unit;

use App\Services\Money\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int}>
     */
    public static function percentages(): array
    {
        return [
            '15% of ৳100' => [10_000, 1_500, 1_500],
            'half a poisha rounds up' => [10, 1_500, 2],      // 1.5 -> 2
            'just under half rounds down' => [3, 1_500, 0],  // 0.45 -> 0
            'zero rate' => [99_999, 0, 0],
            'whole amount' => [12_345, 10_000, 12_345],
            'fractional rate' => [100_000, 750, 7_500],      // 7.5%
        ];
    }

    #[DataProvider('percentages')]
    public function test_a_percentage_is_rounded_half_up_to_the_poisha(int $amount, int $basisPoints, int $expected): void
    {
        $this->assertSame($expected, Money::percentOf($amount, $basisPoints));
    }

    public function test_negative_amounts_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::percentOf(-1, 1_500);
    }

    public function test_an_allocation_always_adds_up_to_the_total(): void
    {
        $cases = [
            [100, [1, 1, 1]],
            [1_000, [3_333, 3_333, 3_334]],
            [7, [50_000, 30_000, 20_000]],
            [12_345, [1, 2, 3, 4, 5]],
            [0, [10, 20]],
        ];

        foreach ($cases as [$total, $weights]) {
            $this->assertSame($total, array_sum(Money::allocate($total, $weights)));
        }
    }

    public function test_an_allocation_is_proportional_and_gives_leftovers_to_the_largest_remainders(): void
    {
        // 100 split three ways: 33.33 each, one poisha left over, which goes
        // to the first of the equal remainders.
        $this->assertSame([34, 33, 33], Money::allocate(100, [1, 1, 1]));

        // 10 split 1:2 is 3.33 and 6.67: the larger remainder gets the extra.
        $this->assertSame([3, 7], Money::allocate(10, [1, 2]));
    }

    public function test_zero_weights_receive_nothing(): void
    {
        $this->assertSame([0, 100, 0], Money::allocate(100, [0, 5, 0]));
        $this->assertSame([0, 0], Money::allocate(100, [0, 0]));
    }
}
