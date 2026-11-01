<?php

namespace App\Services\Accounting;

use App\Enums\AccountingDimension;
use App\Enums\AccountingGrouping;
use Illuminate\Support\Carbon;

/**
 * Shapes the ledger's figures into what each part of the accounting page
 * shows: cards with a comparison, chart points, ranked breakdowns and the
 * profit and loss statement.
 */
class AccountingReport
{
    /**
     * The figures the cards show; each is compared with the period before.
     */
    public const array COMPARED = [
        'orders', 'items_sold', 'gross_sales', 'discounts', 'net_sales', 'delivery_income', 'refunds', 'revenue',
        'vat_collected', 'customers_paid', 'cost_of_goods', 'gross_profit', 'gross_margin_percent', 'courier_charges',
        'expenses', 'operating_costs', 'net_profit', 'net_margin_percent', 'average_order_value',
        'average_profit_per_order', 'average_net_profit_per_order',
    ];

    public function __construct(protected Ledger $ledger) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(AccountingPeriod $period): array
    {
        $current = $this->ledger->figures($period);
        $previousPeriod = $period->previous();
        $previous = $previousPeriod === null ? null : $this->ledger->figures($previousPeriod);

        $figures = [];

        foreach (self::COMPARED as $key) {
            $value = $current[$key];
            $before = $previous[$key] ?? null;

            $figures[$key] = [
                'value' => $value,
                'previous' => $before,
                'change' => match (true) {
                    $before === null || $value === null => null,
                    is_float($value) || is_float($before) => round($value - $before, 1),
                    default => $value - $before,
                },
                // Margins are already percentages, so their change is in
                // points; a percentage of a percentage would mislead.
                'change_percent' => str_ends_with($key, '_percent') || ! is_int($value) || ! is_int($before) || $before === 0
                    ? null
                    : round(($value - $before) * 100 / abs($before), 1),
            ];
        }

        return [
            'period' => $period->toArray(),
            'previous_period' => $previousPeriod?->toArray(),
            'figures' => $figures,
            'missing_costs' => [
                'lines' => $current['uncosted_lines'],
                'sales' => $current['uncosted_sales'],
                'share_percent' => $this->ledger->percent((int) $current['uncosted_sales'], (int) $current['net_sales']),
            ],
        ];
    }

    /**
     * Chart points across the whole period, one per day, week, month or
     * year, with empty ones filled in so the line does not jump.
     *
     * @return array<string, mixed>
     */
    public function timeline(AccountingPeriod $period, AccountingGrouping $grouping): array
    {
        $daily = $this->ledger->daily($period);
        $points = [];

        for ($day = $period->from->copy()->startOfDay(); $day->lte($period->to); $day->addDay()) {
            $start = $this->bucketStart($day, $grouping);
            $key = $start->toDateString();

            if (! isset($points[$key])) {
                $end = $this->bucketEnd($start, $grouping);

                $points[$key] = [
                    'period' => $key,
                    'label' => $this->label($start, $end, $grouping),
                    'from' => ($start->lt($period->from) ? $period->from : $start)->toDateString(),
                    'to' => ($end->gt($period->to) ? $period->to : $end)->toDateString(),
                    'orders' => 0,
                    'net_sales' => 0,
                    'revenue' => 0,
                    'cost_of_goods' => 0,
                    'gross_profit' => 0,
                    'courier_charges' => 0,
                    'expenses' => 0,
                    'net_profit' => 0,
                ];
            }

            foreach ($daily[$day->toDateString()] ?? [] as $figure => $amount) {
                $points[$key][$figure] += $amount;
            }
        }

        $series = array_values($points);

        return [
            'period' => $period->toArray(),
            'group' => $grouping->value,
            'points' => $series,
            'totals' => [
                'orders' => array_sum(array_column($series, 'orders')),
                'net_sales' => array_sum(array_column($series, 'net_sales')),
                'revenue' => array_sum(array_column($series, 'revenue')),
                'cost_of_goods' => array_sum(array_column($series, 'cost_of_goods')),
                'gross_profit' => array_sum(array_column($series, 'gross_profit')),
                'courier_charges' => array_sum(array_column($series, 'courier_charges')),
                'expenses' => array_sum(array_column($series, 'expenses')),
                'net_profit' => array_sum(array_column($series, 'net_profit')),
            ],
        ];
    }

    /**
     * The period split by one dimension, largest first. Past `limit` rows the
     * rest are added up into `others`, so a pie chart still adds up to the
     * whole.
     *
     * @return array<string, mixed>
     */
    public function breakdown(AccountingPeriod $period, AccountingDimension $dimension, string $sort, int $limit): array
    {
        if ($dimension === AccountingDimension::ExpenseCategory) {
            $rows = $this->ledger->expensesByCategory($period);
            usort($rows, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
            $total = array_sum(array_column($rows, 'amount'));

            foreach ($rows as &$row) {
                $row['share_percent'] = $this->ledger->percent($row['amount'], $total);
            }

            unset($row);

            return [
                'period' => $period->toArray(),
                'by' => $dimension->value,
                'measure' => 'expenses',
                'rows' => array_slice($rows, 0, $limit),
                'others' => $this->expenseOthers(array_slice($rows, $limit), $total),
                'totals' => ['count' => array_sum(array_column($rows, 'count')), 'amount' => $total],
            ];
        }

        $rows = match ($dimension) {
            AccountingDimension::Product => $this->ledger->byProduct($period),
            AccountingDimension::Category => $this->ledger->byCategory($period),
            AccountingDimension::PaymentMethod => $this->ledger->byOrder($period, 'payment_method'),
            AccountingDimension::Source => $this->ledger->byOrder($period, 'source'),
            AccountingDimension::District => $this->ledger->byOrder($period, 'district'),
        };

        usort($rows, static fn (array $a, array $b): int => [$b[$sort], $b['sales']] <=> [$a[$sort], $a['sales']]);

        $totalSales = array_sum(array_column($rows, 'sales'));
        $rows = array_map(fn (array $row): array => $row + [
            'margin_percent' => $this->ledger->percent($row['profit'], $row['sales']),
            'share_percent' => $this->ledger->percent($row['sales'], $totalSales),
        ], $rows);

        $rest = array_slice($rows, $limit);
        $totals = $this->totals($rows);

        if ($dimension->isPerLine()) {
            // One order holds several products, so adding the rows up would
            // count it once for each.
            $totals['orders'] = $this->ledger->orders($period)->count();
        }

        return [
            'period' => $period->toArray(),
            'by' => $dimension->value,
            // Per product and category it is the goods alone; per order
            // attribute it is revenue, delivery included and refunds taken off.
            'measure' => $dimension->isPerLine() ? 'goods_sales' : 'revenue',
            'sort' => $sort,
            'rows' => array_slice($rows, 0, $limit),
            'others' => $rest === [] ? null : $this->others($rest, $totalSales),
            'totals' => $totals,
        ];
    }

    /**
     * A profit and loss statement for the period, with the period before
     * alongside. Each line says whether it is an amount, a deduction or a
     * subtotal, so the frontend can indent and bold it.
     *
     * @return array<string, mixed>
     */
    public function profitAndLoss(AccountingPeriod $period): array
    {
        $current = $this->ledger->figures($period);
        $previousPeriod = $period->previous();
        $previous = $previousPeriod === null ? null : $this->ledger->figures($previousPeriod);

        $currentExpenses = $this->expenseAmounts($period);
        $previousExpenses = $previousPeriod === null ? [] : $this->expenseAmounts($previousPeriod);

        $line = static fn (string $key, string $label, string $kind, ?int $amount, ?int $before): array => [
            'key' => $key,
            'label' => $label,
            'kind' => $kind,
            'amount' => $amount,
            'previous' => $before,
        ];

        $figure = static fn (string $key, string $label, string $kind) => $line($key, $label, $kind, (int) $current[$key], $previous === null ? null : (int) $previous[$key]);

        $lines = [
            $figure('gross_sales', 'Gross sales', 'amount'),
            $figure('discounts', 'Less: discounts', 'deduction'),
            $figure('net_sales', 'Net sales', 'subtotal'),
            $figure('delivery_income', 'Delivery charges collected', 'amount'),
            $figure('refunds', 'Less: refunds', 'deduction'),
            $figure('revenue', 'Revenue', 'subtotal'),
            $figure('cost_of_goods', 'Less: cost of goods sold', 'deduction'),
            $figure('gross_profit', 'Gross profit', 'subtotal'),
            $figure('courier_charges', 'Less: courier charges', 'deduction'),
        ];

        $categories = array_unique(array_merge(array_keys($currentExpenses), array_keys($previousExpenses)));
        sort($categories);

        foreach ($categories as $name) {
            $lines[] = $line(
                'expense:'.$name,
                'Less: '.$name,
                'deduction',
                $currentExpenses[$name] ?? 0,
                $previous === null ? null : ($previousExpenses[$name] ?? 0),
            );
        }

        $lines[] = $figure('operating_costs', 'Total operating costs', 'subtotal');
        $lines[] = $figure('net_profit', 'Net profit', 'total');
        $lines[] = $figure('vat_collected', 'VAT collected (owed to the government, not income)', 'memo');

        return [
            'period' => $period->toArray(),
            'previous_period' => $previousPeriod?->toArray(),
            'lines' => $lines,
            'gross_margin_percent' => $current['gross_margin_percent'],
            'net_margin_percent' => $current['net_margin_percent'],
            'missing_costs' => [
                'lines' => $current['uncosted_lines'],
                'sales' => $current['uncosted_sales'],
            ],
        ];
    }

    /**
     * The statement in the shape the report writer takes, for Excel, CSV and
     * PDF.
     *
     * @param  array<string, mixed>  $statement
     * @return array{type: string, label: string, columns: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals: array<string, mixed>, range: array<string, string|null>}
     */
    public function statementReport(array $statement): array
    {
        /** @var array{from: string, to: string} $period */
        $period = $statement['period'];
        /** @var list<array{label: string, amount: int|null, previous: int|null}> $lines */
        $lines = $statement['lines'];
        $comparing = $statement['previous_period'] !== null;

        $columns = [
            ['key' => 'line', 'label' => 'Line', 'type' => 'string'],
            ['key' => 'amount', 'label' => 'This period (BDT)', 'type' => 'money'],
        ];

        if ($comparing) {
            $columns[] = ['key' => 'previous', 'label' => 'Previous period (BDT)', 'type' => 'money'];
        }

        return [
            'type' => 'profit_and_loss',
            'label' => 'Profit and loss',
            'columns' => $columns,
            'rows' => array_map(static fn (array $line): array => [
                'line' => $line['label'],
                'amount' => $line['amount'],
                'previous' => $line['previous'],
            ], $lines),
            'totals' => [],
            'range' => ['from' => $period['from'], 'to' => $period['to']],
        ];
    }

    /**
     * @return array<string, int>
     */
    protected function expenseAmounts(AccountingPeriod $period): array
    {
        $amounts = [];

        foreach ($this->ledger->expensesByCategory($period) as $row) {
            $amounts[$row['label']] = ($amounts[$row['label']] ?? 0) + $row['amount'];
        }

        return $amounts;
    }

    protected function bucketStart(Carbon $day, AccountingGrouping $grouping): Carbon
    {
        return match ($grouping) {
            AccountingGrouping::Day => $day->copy()->startOfDay(),
            AccountingGrouping::Week => $day->copy()->startOfWeek(AccountingPeriod::weekStart()),
            AccountingGrouping::Month => $day->copy()->startOfMonth(),
            AccountingGrouping::Year => $day->copy()->startOfYear(),
        };
    }

    protected function bucketEnd(Carbon $start, AccountingGrouping $grouping): Carbon
    {
        return match ($grouping) {
            AccountingGrouping::Day => $start->copy()->endOfDay(),
            AccountingGrouping::Week => $start->copy()->addDays(6)->endOfDay(),
            AccountingGrouping::Month => $start->copy()->endOfMonth(),
            AccountingGrouping::Year => $start->copy()->endOfYear(),
        };
    }

    protected function label(Carbon $start, Carbon $end, AccountingGrouping $grouping): string
    {
        return match ($grouping) {
            AccountingGrouping::Day => $start->format('j M Y'),
            AccountingGrouping::Week => $start->format('j M').' - '.$end->format('j M Y'),
            AccountingGrouping::Month => $start->format('M Y'),
            AccountingGrouping::Year => $start->format('Y'),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    protected function totals(array $rows): array
    {
        $totals = [];

        foreach (['orders', 'quantity', 'sales', 'cost', 'profit'] as $key) {
            $totals[$key] = (int) array_sum(array_column($rows, $key));
        }

        return $totals;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    protected function others(array $rows, int $totalSales): array
    {
        $totals = $this->totals($rows);

        // Orders cannot be added across products - one order holds several -
        // so the remainder gives the rows it stands for instead.
        unset($totals['orders']);

        return ['rows' => count($rows)] + $totals + [
            'margin_percent' => $this->ledger->percent($totals['profit'], $totals['sales']),
            'share_percent' => $this->ledger->percent($totals['sales'], $totalSales),
        ];
    }

    /**
     * @param  list<array{key: int, label: string, count: int, amount: int}>  $rows
     * @return array<string, mixed>|null
     */
    protected function expenseOthers(array $rows, int $total): ?array
    {
        if ($rows === []) {
            return null;
        }

        $amount = array_sum(array_column($rows, 'amount'));

        return [
            'rows' => count($rows),
            'count' => array_sum(array_column($rows, 'count')),
            'amount' => $amount,
            'share_percent' => $this->ledger->percent($amount, $total),
        ];
    }
}
