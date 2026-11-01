<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What an expense was for: rent, salaries, marketing. The owner keeps the
 * list. Deleting a category hides it from new expenses; the ones already
 * entered under it keep its name.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
#[Fillable(['name', 'description'])]
class ExpenseCategory extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @return HasMany<Expense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
