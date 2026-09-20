<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Banner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A banner in the back office, with its schedule and whether it is showing
 * right now.
 *
 * @mixin Banner
 */
class BannerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'button_label' => $this->button_label,
            'link_url' => $this->link_url,
            'is_active' => $this->is_active,
            'position' => $this->position,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'is_live' => $this->is_active
                && ($this->starts_at === null || $this->starts_at->isPast())
                && ($this->ends_at === null || $this->ends_at->isFuture()),
            'image' => ImageResource::make($this->whenLoaded('image')),
            'mobile_image' => ImageResource::make($this->whenLoaded('mobileImage')),
        ];
    }
}
