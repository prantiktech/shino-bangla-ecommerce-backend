<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An expense category, with how many expenses are entered under it and what
 * they add up to, in poisha.
 *
 * @mixin ExpenseCategory
 */
class ExpenseCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'expenses_count' => $this->whenCounted('expenses'),
            // A category with nothing under it sums to null; it is ৳0.
            'expenses_total' => $this->when(
                array_key_exists('expenses_sum_amount', $this->resource->getAttributes()),
                fn (): int => (int) $this->resource->getAttribute('expenses_sum_amount'),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
