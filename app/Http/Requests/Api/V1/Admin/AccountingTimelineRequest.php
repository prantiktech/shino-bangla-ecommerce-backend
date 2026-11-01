<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\AccountingGrouping;
use App\Http\Requests\Api\V1\Admin\Concerns\ReadsAccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Chart points for a period, `group`ed by day, week, month or year. Left
 * out, the grouping follows the length of the period: days up to two
 * months, weeks up to a year, months beyond.
 */
class AccountingTimelineRequest extends FormRequest
{
    use ReadsAccountingPeriod;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->periodRules(),
            'group' => ['sometimes', Rule::enum(AccountingGrouping::class)],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [...$this->periodChecks(), function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $grouping = $this->grouping();

            if ($this->period()->days() > $grouping->maxDays()) {
                $validator->errors()->add('group', "That is too long a period to show by {$grouping->value}. Choose a longer grouping or a shorter period.");
            }
        }];
    }

    public function grouping(): AccountingGrouping
    {
        $chosen = AccountingGrouping::tryFrom($this->string('group')->toString());

        if ($chosen !== null) {
            return $chosen;
        }

        $days = $this->period()->days();

        return match (true) {
            $days <= 62 => AccountingGrouping::Day,
            $days <= 366 => AccountingGrouping::Week,
            default => AccountingGrouping::Month,
        };
    }
}
