<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Admin\ContactMessageResource;
use App\Models\ContactMessage;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Messages sent through the shop's contact form. Requires `content.view`;
 * marking them read or deleting them needs `content.update` and
 * `content.delete`.
 *
 * Replying happens by email or phone, outside this API - what is recorded here
 * is only that somebody dealt with it.
 */
class ContactMessageController extends Controller
{
    public function __construct(protected AuditLogger $audit) {}

    /**
     * Messages, newest first. `unread=1` shows only those nobody has opened.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = ContactMessage::query()->with('sender:id,name');

        if ($request->boolean('unread')) {
            $query->where('is_read', false);
        }

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(static fn ($query) => $query
                ->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term)
                ->orWhere('subject', 'like', $term));
        }

        $messages = $query->orderByDesc('id')->paginate($this->perPage($request));

        return ContactMessageResource::collection($messages)->additional(['meta' => [
            'unread' => ContactMessage::query()->where('is_read', false)->count(),
        ]]);
    }

    /**
     * One message. Opening it marks it read.
     */
    public function show(ContactMessage $contactMessage): ContactMessageResource
    {
        if (! $contactMessage->is_read) {
            $contactMessage->forceFill(['is_read' => true])->save();
        }

        return new ContactMessageResource($contactMessage->load('sender:id,name'));
    }

    /**
     * Record that the shop has answered this one.
     */
    public function markReplied(Request $request, ContactMessage $contactMessage): ContactMessageResource
    {
        $contactMessage->forceFill(['is_read' => true, 'replied_at' => now()])->save();

        $this->audit->record(
            ActivityLogName::Admin,
            'contact_message_replied',
            "Marked the message from {$contactMessage->name} as replied",
            subject: $contactMessage,
            causer: $this->authenticatedUser($request),
        );

        return new ContactMessageResource($contactMessage->refresh()->load('sender:id,name'));
    }

    public function destroy(Request $request, ContactMessage $contactMessage): JsonResponse
    {
        $this->audit->record(
            ActivityLogName::Admin,
            'contact_message_deleted',
            "Deleted the message from {$contactMessage->name}",
            subject: $contactMessage,
            changes: ['old' => [
                'name' => $contactMessage->name,
                'email' => $contactMessage->email,
                'phone' => $contactMessage->phone,
                'subject' => $contactMessage->subject,
            ]],
            causer: $this->authenticatedUser($request),
        );

        $contactMessage->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
