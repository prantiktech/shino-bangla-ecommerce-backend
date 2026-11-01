<?php

namespace App\Http\Requests\Api\V1\Admin\Concerns;

use App\Enums\AccountingBasis;
use App\Enums\AccountingPreset;
use App\Services\Accounting\AccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The period every accounting endpoint takes: a ready-made `preset`, or
 * `from` and `to`; and the `basis` an order counts as a sale on. With
 * neither, the last 30 days.
 */
trait ReadsAccountingPeriod
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function periodRules(): array
    {
        return [
            'preset' => ['sometimes', Rule::enum(AccountingPreset::class)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'basis' => ['sometimes', Rule::enum(AccountingBasis::class)],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    protected function periodChecks(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['from', 'to', 'preset']) || $this->filled('preset')) {
                return;
            }

            $period = $this->period();

            if ($period->from->gt($period->to)) {
                $validator->errors()->add('from', 'The start of the period must not be after its end.');
            }
        }];
    }

    public function period(): AccountingPeriod
    {
        $basis = AccountingBasis::tryFrom($this->string('basis')->toString()) ?? AccountingBasis::Delivered;
        $preset = AccountingPreset::tryFrom($this->string('preset')->toString());

        if ($preset !== null) {
            return AccountingPeriod::fromPreset($preset, $basis);
        }

        $to = $this->filled('to') ? Carbon::parse($this->string('to')->toString())->endOfDay() : Carbon::today()->endOfDay();
        $from = $this->filled('from') ? Carbon::parse($this->string('from')->toString())->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return new AccountingPeriod($from, $to, $basis);
    }
}
