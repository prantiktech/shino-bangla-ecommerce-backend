<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Admin\Concerns\ReadsAccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Stock bought in a period, and what is on the shelf now.
 */
class AccountingStockRequest extends FormRequest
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
