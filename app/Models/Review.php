<?php

namespace App\Models;

use App\Enums\ReviewSource;
use App\Enums\ReviewStatus;
use App\Models\Concerns\HasMedia;
use App\Models\Concerns\LogsAdminChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What somebody thought of a product: a registered customer, or a review
 * staff entered in the back office under the name to show.
 *
 * Only visible once an administrator has approved it and nobody has hidden it
 * since - {@see scopeVisible()} is the single definition of that, used by the
 * product page, the averages and the home page alike, so they can never
 * disagree about which reviews count.
 *
 * @property int $id
 * @property int $product_id
 * @property int|null $user_id
 * @property ReviewSource $source
 * @property string|null $reviewer_name
 * @property int|null $created_by
 * @property int|null $order_id
 * @property int|null $order_item_id
 * @property int $rating
 * @property string|null $comment
 * @property ReviewStatus $status
 * @property bool $is_hidden
 * @property bool $is_featured
 * @property \Illuminate\Support\Carbon|null $admin_edited_at
 * @property string|null $rejection_reason
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property int|null $moderated_by
 * @property \Illuminate\Support\Carbon|null $created_at
 */
#[Fillable(['rating', 'comment'])]
class Review extends Model
{
    use HasMedia, LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => ReviewStatus::Pending->value,
        'source' => ReviewSource::Customer->value,
        'is_hidden' => false,
        'is_featured' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'status' => ReviewStatus::class,
            'source' => ReviewSource::class,
            'is_hidden' => 'boolean',
            'is_featured' => 'boolean',
            'admin_edited_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Reviews the shop is showing: approved, and not taken down since.
     *
     * @param  Builder<Review>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->where('status', ReviewStatus::Approved)->where('is_hidden', false);
    }

    public function isVisible(): bool
    {
        return $this->status->isPublishable() && ! $this->is_hidden;
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * The member of staff who entered a store review.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * The name the review is shown under: the customer's own, or the one
     * staff typed for a store review.
     */
    public function authorName(): ?string
    {
        $name = $this->source === ReviewSource::Store ? $this->reviewer_name : $this->author?->name;

        return $name === null || trim($name) === '' ? null : trim($name);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by')->withTrashed();
    }

    /**
     * Photos the customer sent with the review.
     *
     * @return MorphMany<Media, $this>
     */
    public function photos(): MorphMany
    {
        return $this->mediaMany('review');
    }
}
