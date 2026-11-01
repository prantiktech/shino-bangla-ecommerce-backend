<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\AccountingDimension;
use App\Http\Requests\Api\V1\Admin\Concerns\ReadsAccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A period split `by` product, category, payment method, source, district
 * or expense category. `sort` ranks the rows (`sales` by default), `limit`
 * says how many come back before the rest are added up as `others`.
 */
class AccountingBreakdownRequest extends FormRequest
{
    use ReadsAccountingPeriod;

    public const array SORTS = ['sales', 'profit', 'cost', 'quantity', 'orders'];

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
            'by' => ['required', Rule::enum(AccountingDimension::class)],
            'sort' => ['sometimes', Rule::in(self::SORTS)],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return $this->periodChecks();
    }

    public function dimension(): AccountingDimension
    {
        return AccountingDimension::from($this->string('by')->toString());
    }

    public function sort(): string
    {
        return $this->filled('sort') ? $this->string('sort')->toString() : 'sales';
    }

    public function limit(): int
    {
        return $this->integer('limit', 10);
    }
}
