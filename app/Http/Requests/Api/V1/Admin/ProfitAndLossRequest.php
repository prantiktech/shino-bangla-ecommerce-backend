<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Admin\Concerns\ReadsAccountingPeriod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The profit and loss statement for a period. With `format` (`xlsx`, `csv`
 * or `pdf`) it comes back as a file to download instead of JSON.
 */
class ProfitAndLossRequest extends FormRequest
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
            'format' => ['sometimes', Rule::in(['xlsx', 'csv', 'pdf'])],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return $this->periodChecks();
    }

    public function fileFormat(): ?string
    {
        return $this->filled('format') ? $this->string('format')->toString() : null;
    }
}
