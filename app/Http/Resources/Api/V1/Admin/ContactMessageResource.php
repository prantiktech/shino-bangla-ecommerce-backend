<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\ContactMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message from the contact form. The sender's IP address is never returned:
 * only a hash of it is kept, for spotting floods.
 *
 * @mixin ContactMessage
 */
class ContactMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'subject' => $this->subject,
            'message' => $this->message,
            'is_read' => $this->is_read,
            'replied_at' => $this->replied_at,
            'customer' => $this->whenLoaded('sender', fn () => $this->sender === null ? null : [
                'id' => $this->sender->id,
                'name' => $this->sender->name,
            ]),
            'created_at' => $this->created_at,
        ];
    }
}
