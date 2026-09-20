<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Storefront\StoreContactMessageRequest;
use App\Models\ContactMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shop's contact form.
 *
 * Open to anybody, so it carries a honeypot and its own rate limit. A message
 * sent by a signed-in customer records who they are, which saves staff asking.
 */
class ContactMessageController extends Controller
{
    public function store(StoreContactMessageRequest $request): JsonResponse
    {
        $user = $request->user();

        $message = new ContactMessage;
        $message->forceFill([
            'name' => $request->string('name')->toString(),
            'email' => $request->filled('email') ? $request->string('email')->toString() : null,
            'phone' => $request->filled('phone') ? $request->string('phone')->toString() : null,
            'subject' => $request->filled('subject') ? $request->string('subject')->toString() : null,
            'message' => $request->string('message')->toString(),
            'user_id' => $user instanceof User ? $user->id : null,
            'ip_hash' => $this->ipHash($request->ip()),
        ])->save();

        return response()->json([
            'data' => ['id' => $message->id, 'message' => 'Thank you. We will be in touch.'],
        ], Response::HTTP_CREATED);
    }

    /**
     * Hashed, not stored: enough to spot one address flooding the form,
     * without keeping anybody's IP address.
     */
    protected function ipHash(?string $ip): ?string
    {
        return $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
