<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Analytics\VisitorCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Somebody is looking at this." Public, and deliberately cheap.
 *
 * The counting happens after the response has been sent, so a visitor never
 * waits for the shop's bookkeeping. Nothing identifying is stored: the visitor
 * becomes a one-day hash that cannot be read back or followed to tomorrow.
 *
 * `product_slug` is optional - without it this is just a page view, which is
 * what the visitor count is built from.
 */
class TrackViewController extends Controller
{
    public function __invoke(Request $request, VisitorCounter $visitors): JsonResponse
    {
        $slug = $request->string('product_slug')->toString();

        $product = $slug === ''
            ? null
            : Product::query()->where('slug', $slug)->first(['id']);

        // Deferred: the shopper's page does not wait on this, and a failure
        // here must never break the page they were looking at.
        defer(static fn () => $visitors->record($request, $product));

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
