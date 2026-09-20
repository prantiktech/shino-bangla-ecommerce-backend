<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\HomeSection;
use App\Models\HomeSectionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A home page section in the editor.
 *
 * @mixin HomeSection
 */
class HomeSectionResource extends JsonResource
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
            'heading' => $this->heading(),
            'subtitle' => $this->subtitle,
            'is_active' => $this->is_active,
            'position' => $this->position,
            'settings' => $this->settings,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'picks_items' => $this->type->isPicked(),
            'item_ids' => $this->whenLoaded('items', fn () => $this->items
                ->map(static fn (HomeSectionItem $item): int => $item->item_id)
                ->values()
                ->all()),
        ];
    }
}
