<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Admin\Concerns\ReadsAccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The accounting cards for a period: `preset`, or `from` and `to`, and the
 * `basis` a sale counts on.
 */
class AccountingSummaryRequest extends FormRequest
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
