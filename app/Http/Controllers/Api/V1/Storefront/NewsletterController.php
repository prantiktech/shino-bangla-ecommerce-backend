<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Storefront\SubscribeRequest;
use App\Models\NewsletterSubscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mailing list.
 *
 * Subscribing answers the same way whether the address was already on the list
 * or not: telling a stranger which addresses are subscribed would be a way of
 * checking who shops here. Subscribing again simply un-does an earlier
 * unsubscribe.
 */
class NewsletterController extends Controller
{
    public function subscribe(SubscribeRequest $request): JsonResponse
    {
        $email = mb_strtolower($request->string('email')->toString());

        $subscriber = NewsletterSubscriber::query()->where('email', $email)->first();

        if ($subscriber === null) {
            $subscriber = new NewsletterSubscriber;
            $subscriber->forceFill([
                'email' => $email,
                'token' => Str::random(48),
                'source' => $request->filled('source') ? $request->string('source')->toString() : 'footer',
                'subscribed_at' => now(),
            ])->save();
        } elseif (! $subscriber->isSubscribed()) {
            $subscriber->forceFill(['unsubscribed_at' => null, 'subscribed_at' => now()])->save();
        }

        return response()->json([
            'data' => ['message' => 'Thank you. You are on the list.'],
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Leave the list, by the token in the footer of every email. No account
     * and no password: an unsubscribe link that asks people to sign in is an
     * unsubscribe link that does not work.
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $token = trim((string) $request->input('token', ''));

        $subscriber = $token === '' ? null : NewsletterSubscriber::query()->where('token', $token)->first();

        $subscriber?->forceFill(['unsubscribed_at' => now()])->save();

        // The same answer either way, so a stale link does not look broken.
        return response()->json(['data' => ['message' => 'You will not hear from us again.']]);
    }
}
