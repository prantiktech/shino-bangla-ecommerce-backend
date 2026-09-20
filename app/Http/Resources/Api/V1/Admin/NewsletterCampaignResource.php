<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\NewsletterCampaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NewsletterCampaign
 */
class NewsletterCampaignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'subject' => $this->subject,
            'body' => $this->body,
            'status' => $this->status,
            'recipient_count' => $this->recipient_count,
            'sent_count' => $this->sent_count,
            'scheduled_at' => $this->scheduled_at,
            'sent_at' => $this->sent_at,
            'author' => $this->whenLoaded('author', fn () => $this->author?->name),
            'created_at' => $this->created_at,
        ];
    }
}
