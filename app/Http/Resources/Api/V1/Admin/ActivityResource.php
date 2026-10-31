<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Services\Audit\SubjectType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Activitylog\Models\Activity;

/**
 * One entry in the activity log.
 *
 * `changes` is the before-and-after of whatever was edited, which is the point
 * of keeping the log at all: not that somebody changed a price, but what it
 * was and what it became.
 *
 * @mixin Activity
 */
class ActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $properties */
        $properties = $this->properties?->toArray() ?? [];

        // Spatie keeps the before-and-after in its own column, not among the
        // properties - reading it from the wrong place is how a log that
        // looks complete turns out to record nothing.
        /** @var array<string, mixed> $changes */
        $changes = $this->attribute_changes?->toArray() ?? [];

        return [
            'id' => $this->id,
            'log' => $this->log_name,
            'event' => $this->event,
            'description' => $this->description,
            'causer' => $this->whenLoaded('causer', fn () => $this->causer === null ? null : [
                'id' => $this->causer->getKey(),
                'name' => $this->causer->name ?? null,
            ]),
            'subject' => $this->subject_type === null ? null : [
                'type' => SubjectType::nameOf($this->subject_type),
                'id' => $this->subject_id,
            ],
            'changes' => [
                'old' => $changes['old'] ?? null,
                'new' => $changes['attributes'] ?? null,
            ],
            // Everything else the entry carried: the address it came from,
            // the request id, whatever the caller thought worth recording.
            'context' => $properties,
            'created_at' => $this->created_at,
        ];
    }
}
