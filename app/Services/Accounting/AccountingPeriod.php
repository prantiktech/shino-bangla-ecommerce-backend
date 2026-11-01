<?php

namespace App\Services\Accounting;

use App\Enums\AccountingBasis;
use App\Enums\AccountingPreset;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * The days an accounting figure covers, and when an order counts as a sale
 * within them. Always whole days: `from` is the start of its day, `to` the
 * end of its.
 */
final readonly class AccountingPeriod
{
    public function __construct(
        public Carbon $from,
        public Carbon $to,
        public AccountingBasis $basis = AccountingBasis::Delivered,
        public ?AccountingPreset $preset = null,
    ) {}

    /**
     * A ready-made period, as of today.
     */
    public static function fromPreset(AccountingPreset $preset, AccountingBasis $basis): self
    {
        $today = Carbon::today();
        $weekStart = self::weekStart();

        [$from, $to] = match ($preset) {
            AccountingPreset::Today => [$today->copy(), $today->copy()],
            AccountingPreset::Yesterday => [$today->copy()->subDay(), $today->copy()->subDay()],
            AccountingPreset::ThisWeek => [$today->copy()->startOfWeek($weekStart), $today->copy()],
            AccountingPreset::LastWeek => [
                $today->copy()->startOfWeek($weekStart)->subWeek(),
                $today->copy()->startOfWeek($weekStart)->subDay(),
            ],
            AccountingPreset::Last7Days => [$today->copy()->subDays(6), $today->copy()],
            AccountingPreset::ThisMonth => [$today->copy()->startOfMonth(), $today->copy()],
            AccountingPreset::LastMonth => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            AccountingPreset::Last30Days => [$today->copy()->subDays(29), $today->copy()],
            AccountingPreset::ThisYear => [$today->copy()->startOfYear(), $today->copy()],
            AccountingPreset::LastYear => [$today->copy()->subYear()->startOfYear(), $today->copy()->subYear()->endOfYear()],
            AccountingPreset::AllTime => [self::firstDay(), $today->copy()],
        };

        return new self($from->startOfDay(), $to->endOfDay(), $basis, $preset);
    }

    /**
     * What "vs the previous period" compares against. Month and year presets
     * compare like for like - this month so far against the same days of last
     * month, last month against the whole month before; anything else against
     * the same number of days immediately before. None for all time.
     */
    public function previous(): ?self
    {
        $shifted = fn (string $unit): self => new self(
            $unit === 'month' ? $this->from->copy()->subMonthNoOverflow()->startOfDay() : $this->from->copy()->subYearNoOverflow()->startOfDay(),
            $unit === 'month' ? $this->to->copy()->subMonthNoOverflow()->endOfDay() : $this->to->copy()->subYearNoOverflow()->endOfDay(),
            $this->basis,
        );

        switch ($this->preset) {
            case AccountingPreset::AllTime:
                return null;
            case AccountingPreset::ThisMonth:
                return $shifted('month');
            case AccountingPreset::LastMonth:
                $month = $this->from->copy()->subMonthNoOverflow();

                return new self($month->copy()->startOfMonth(), $month->copy()->endOfMonth(), $this->basis);
            case AccountingPreset::ThisYear:
            case AccountingPreset::LastYear:
                return $shifted('year');
            default:
                break;
        }

        $days = $this->days();
        $to = $this->from->copy()->subDay()->endOfDay();

        return new self($to->copy()->subDays($days - 1)->startOfDay(), $to, $this->basis);
    }

    /**
     * How many calendar days the period covers, counting both ends.
     */
    public function days(): int
    {
        return (int) $this->from->copy()->startOfDay()->diffInDays($this->to->copy()->startOfDay()) + 1;
    }

    /**
     * @return array{from: string, to: string, days: int, basis: string, preset: string|null}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'days' => $this->days(),
            'basis' => $this->basis->value,
            'preset' => $this->preset?->value,
        ];
    }

    /**
     * The day weeks start on, as Carbon numbers it (0 is Sunday).
     */
    public static function weekStart(): int
    {
        $day = strtolower((string) config('accounting.week_starts_on', 'saturday'));
        $days = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        $index = array_search($day, $days, true);

        return is_int($index) ? $index : Carbon::SATURDAY;
    }

    /**
     * The day of the shop's first order, or today when there is none yet.
     */
    protected static function firstDay(): Carbon
    {
        $first = Order::query()->min('placed_at');

        return is_string($first) ? Carbon::parse($first)->startOfDay() : Carbon::today();
    }
}
