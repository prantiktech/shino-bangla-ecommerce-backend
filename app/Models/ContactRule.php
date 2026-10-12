<?php

namespace App\Models;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A phone number or IP address staff have blocked, or a phone number they
 * have vouched for. Phone numbers are stored as +8801XXXXXXXXX.
 *
 * @property int $id
 * @property ContactRuleType $type
 * @property string $value
 * @property ContactRuleKind $rule
 * @property string|null $reason
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class ContactRule extends Model
{
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContactRuleType::class,
            'rule' => ContactRuleKind::class,
        ];
    }

    /**
     * The member of staff who set it.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
