<?php

namespace App\Models;

use App\Enums\CampaignStatus;
use App\Models\Concerns\LogsAdminChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One mailing to the list. Sent in queued chunks, so `sent_count` climbs as
 * the queue works through it.
 *
 * @property int $id
 * @property string $subject
 * @property string $body
 * @property CampaignStatus $status
 * @property int $recipient_count
 * @property int $sent_count
 * @property \Illuminate\Support\Carbon|null $scheduled_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property int|null $user_id
 */
#[Fillable(['subject', 'body', 'scheduled_at'])]
class NewsletterCampaign extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => CampaignStatus::Draft->value,
        'recipient_count' => 0,
        'sent_count' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CampaignStatus::class,
            'recipient_count' => 'integer',
            'sent_count' => 'integer',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
