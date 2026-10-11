<?php

namespace App\Http\Resources\Api\V1\Storefront;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Media;
use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A review as the shop shows it.
 *
 * The author is given by first name only - a review is not a reason to publish
 * somebody's full name to the world. `status` and the moderation fields appear
 * only for the customer reading their own reviews, who needs to know whether
 * theirs has been approved yet.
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
        // A store review has no customer: without the null check, a signed-out
        // visitor (no id) would count as its author.
        $isAuthor = $this->user_id !== null && $request->user()?->getAuthIdentifier() === $this->user_id;

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            // Not whenLoaded(): a store review has no customer, so the loaded
            // relation is null and whenLoaded() would never ask for the name.
            'author' => $this->when($this->resource->relationLoaded('author'), fn () => $this->shortName()),
            'photos' => $this->whenLoaded('photos', fn () => $this->photos
                ->map(static fn (Media $photo): array => (new ImageResource($photo))->resolve())
                ->all()),
            'is_edited' => $this->admin_edited_at !== null,
            'created_at' => $this->created_at,

            // The writer's own view of it: has anybody looked at it yet.
            'status' => $this->when($isAuthor, fn () => $this->status),
            'rejection_reason' => $this->when($isAuthor, fn () => $this->rejection_reason),
            'product' => $this->whenLoaded('product', fn () => $this->product === null ? null : [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'slug' => $this->product->slug,
            ]),
        ];
    }

    /**
     * "Rafi A." rather than "Rafi Ahmed". Store reviews are shortened the same
     * way, so the two kinds look alike.
     */
    protected function shortName(): ?string
    {
        $name = (string) $this->resource->authorName();

        if ($name === '') {
            return null;
        }

        $parts = preg_split('/\s+/', $name) ?: [$name];
        $first = array_shift($parts);

        return $parts === [] ? $first : $first.' '.mb_strtoupper(mb_substr((string) $parts[count($parts) - 1], 0, 1)).'.';
    }
}
