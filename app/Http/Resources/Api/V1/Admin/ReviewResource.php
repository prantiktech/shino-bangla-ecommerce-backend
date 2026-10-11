<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Media;
use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A review as the moderation queue shows it: the whole of it, who wrote it,
 * what it is about, and what has been done to it.
 *
 * @mixin Review
 */
class ReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'status' => $this->status,
            'is_hidden' => $this->is_hidden,
            'is_featured' => $this->is_featured,
            'is_visible' => $this->isVisible(),
            'rejection_reason' => $this->rejection_reason,
            'edited_by_shop' => $this->admin_edited_at !== null,
            // `customer` or `store`. Only the back office sees it; the
            // storefront shows both kinds alike.
            'source' => $this->source,
            // Not whenLoaded(): a store review has no customer, so the loaded
            // relation is null and whenLoaded() would never ask for the name.
            'author_name' => $this->when($this->resource->relationLoaded('author'), fn () => $this->resource->authorName()),
            'author' => $this->whenLoaded('author', fn () => $this->author === null ? null : [
                'id' => $this->author->id,
                'name' => $this->author->name,
            ]),
            'reviewer_name' => $this->reviewer_name,
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'product' => $this->whenLoaded('product', fn () => $this->product === null ? null : [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'slug' => $this->product->slug,
            ]),
            'order_id' => $this->order_id,
            'photos' => $this->whenLoaded('photos', fn () => $this->photos
                ->map(static fn (Media $photo): array => (new ImageResource($photo))->resolve())
                ->all()),
            'moderated_by' => $this->whenLoaded('moderator', fn () => $this->moderator?->name),
            'approved_at' => $this->approved_at,
            'created_at' => $this->created_at,
        ];
    }
}
