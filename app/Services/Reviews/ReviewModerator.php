<?php

namespace App\Services\Reviews;

use App\Enums\ActivityLogName;
use App\Enums\ReviewSource;
use App\Enums\ReviewStatus;
use App\Models\Review;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Media\MediaAttacher;
use Illuminate\Support\Facades\DB;

/**
 * What staff can do with reviews: decide on a customer's, or enter one of
 * their own from the back office.
 *
 * Every decision goes through here so that two things always happen together:
 * the change is written down with who made it, and the product's star rating
 * is recounted. A review that quietly changed the average without a trace of
 * who changed it would be worse than no moderation at all.
 *
 * Editing a customer's words is deliberately offered - the owner asked for it,
 * to fix a phone number or an address somebody typed into a review - and is
 * marked on the review (`admin_edited_at`), with the original kept in the
 * activity log's before-and-after.
 */
class ReviewModerator
{
    public function __construct(
        protected RatingAggregator $ratings,
        protected AuditLogger $audit,
        protected MediaAttacher $media,
    ) {}

    public function approve(Review $review, User $actor): Review
    {
        return $this->apply($review, $actor, 'review_approved', [
            'status' => ReviewStatus::Approved,
            'is_hidden' => false,
            'rejection_reason' => null,
            'approved_at' => now(),
        ]);
    }

    public function reject(Review $review, User $actor, ?string $reason = null): Review
    {
        return $this->apply($review, $actor, 'review_rejected', [
            'status' => ReviewStatus::Rejected,
            'rejection_reason' => $reason,
            'approved_at' => null,
        ]);
    }

    /**
     * Take an approved review down, or put it back. Reversible on purpose:
     * hiding is not the same as deciding it should never have been shown.
     */
    public function setHidden(Review $review, User $actor, bool $hidden): Review
    {
        return $this->apply($review, $actor, $hidden ? 'review_hidden' : 'review_unhidden', [
            'is_hidden' => $hidden,
        ]);
    }

    /**
     * Mark an approved review for the home page. Only a review the shop is
     * actually showing can be featured on it.
     */
    public function setFeatured(Review $review, User $actor, bool $featured): Review
    {
        return $this->apply($review, $actor, $featured ? 'review_featured' : 'review_unfeatured', [
            'is_featured' => $featured && $review->isVisible(),
        ]);
    }

    /**
     * Enter a review from the back office, under the name staff give it.
     *
     * It is the shop's own entry, so it goes live at once and counts in the
     * product's average. It has no customer account behind it; `source` and
     * `created_by` record where it came from, for the shop's eyes only.
     *
     * @param  list<int>  $photoIds
     */
    public function create(User $actor, int $productId, string $reviewerName, int $rating, ?string $comment, array $photoIds = []): Review
    {
        $review = DB::transaction(function () use ($actor, $productId, $reviewerName, $rating, $comment, $photoIds): Review {
            $review = new Review;
            $review->forceFill([
                'product_id' => $productId,
                'source' => ReviewSource::Store,
                'reviewer_name' => $reviewerName,
                'rating' => $rating,
                'comment' => $comment,
                'status' => ReviewStatus::Approved,
                'approved_at' => now(),
                'moderated_by' => $actor->id,
                'created_by' => $actor->id,
            ])->save();

            if ($photoIds !== []) {
                $this->media->sync($review, 'review', $photoIds, 'photo_ids');
            }

            return $review;
        });

        $this->audit->record(
            ActivityLogName::Admin,
            'review_created',
            "Review #{$review->id} entered for product {$productId} as {$reviewerName}",
            subject: $review,
            changes: ['attributes' => ['reviewer_name' => $reviewerName, 'rating' => $rating, 'comment' => $comment]],
            causer: $actor,
        );

        $this->ratings->refresh($productId);

        return $review->refresh();
    }

    /**
     * Change what the review says. The previous wording survives in the
     * activity log.
     *
     * A customer's review is marked as edited by the shop; a store review is
     * the shop's own words, so editing it marks nothing. Only a store review
     * has a name that can be changed.
     */
    public function edit(Review $review, User $actor, ?string $comment, ?int $rating = null, ?string $reviewerName = null): Review
    {
        $changes = ['comment' => $comment];

        if ($review->source === ReviewSource::Customer) {
            $changes['admin_edited_at'] = now();
        }

        if ($rating !== null) {
            $changes['rating'] = $rating;
        }

        if ($reviewerName !== null && $review->source === ReviewSource::Store) {
            $changes['reviewer_name'] = $reviewerName;
        }

        return $this->apply($review, $actor, 'review_edited', $changes);
    }

    /**
     * Remove a review. Soft, like every other delete here - it stops counting
     * and stops being shown, and is still there if the decision is questioned.
     */
    public function delete(Review $review, User $actor): void
    {
        $productId = $review->product_id;

        $this->audit->record(
            ActivityLogName::Admin,
            'review_deleted',
            "Review #{$review->id} deleted",
            subject: $review,
            properties: ['rating' => $review->rating, 'product_id' => $productId],
            causer: $actor,
        );

        $review->delete();
        $this->ratings->refresh($productId);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    protected function apply(Review $review, User $actor, string $event, array $changes): Review
    {
        $before = array_intersect_key($review->getOriginal(), $changes);

        $review->forceFill($changes + ['moderated_by' => $actor->id])->save();

        $this->audit->record(
            ActivityLogName::Admin,
            $event,
            "Review #{$review->id} on product {$review->product_id}",
            subject: $review,
            changes: ['old' => $before, 'attributes' => $changes],
            causer: $actor,
        );

        $this->ratings->refresh($review->product_id);

        return $review->refresh();
    }
}
