<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Media
 */
class MediaResource extends JsonResource
{
    /**
     * `id` is what a form submits to attach the image to a product, category
     * or banner. `sizes` holds a link per rendition (thumb, card, full); pick
     * the smallest that fits rather than always loading `url`.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'sizes' => $this->sizes,
            'width' => $this->width,
            'height' => $this->height,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'alt' => $this->alt,
            'is_attached' => $this->model_id !== null,
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
