<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money the shop spent that is not stock - rent, a salary, an advert. Taken
 * off gross profit on the accounting page. Money in poisha.
 *
 * @property int $id
 * @property int $expense_category_id
 * @property int $amount
 * @property \Illuminate\Support\Carbon $spent_on
 * @property string $description
 * @property string|null $paid_via
 * @property string|null $reference
 * @property string|null $note
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
#[Fillable(['expense_category_id', 'amount', 'spent_on', 'description', 'paid_via', 'reference', 'note'])]
class Expense extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'spent_on' => 'date',
        ];
    }

    /**
     * Its category, even if that has since been deleted.
     *
     * @return BelongsTo<ExpenseCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id')->withTrashed();
    }

    /**
     * Who entered it.
     *
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
