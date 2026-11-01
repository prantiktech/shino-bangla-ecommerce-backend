<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Admin\Concerns\ReadsAccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Money collected, owed and refunded, for a period.
 */
class AccountingCashRequest extends FormRequest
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
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [...$this->periodChecks()];
    }
}
