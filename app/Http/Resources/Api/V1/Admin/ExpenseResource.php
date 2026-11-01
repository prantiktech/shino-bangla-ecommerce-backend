<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One expense. `amount` is in poisha; `spent_on` is a date, `Y-m-d`.
 *
 * @mixin Expense
 */
class ExpenseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'deleted' => $this->category->trashed(),
            ]),
            'amount' => $this->amount,
            'spent_on' => $this->spent_on->toDateString(),
            'description' => $this->description,
            'paid_via' => $this->paid_via,
            'reference' => $this->reference,
            'note' => $this->note,
            'recorded_by' => $this->whenLoaded('recordedBy', fn () => $this->recordedBy === null ? null : [
                'id' => $this->recordedBy->id,
                'name' => $this->recordedBy->name,
            ]),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
