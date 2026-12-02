<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Storefront\StoreBusinessApplicationRequest;
use App\Models\User;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Business\BusinessApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public B2B request (quotation) form. Anyone may send one; a signed-in
 * customer's request is linked to their account.
 */
class BusinessApplicationController extends Controller
{
    /**
     * Ask for a quotation: who is asking, what they need, and any files.
     *
     * Refused with `BUSINESS_APPLICATION_EXISTS` while an earlier request
     * from the same mobile number is still being dealt with.
     */
    public function store(
        StoreBusinessApplicationRequest $request,
        BusinessApplicationService $applications,
        IdentifierNormalizer $numbers,
    ): JsonResponse {
        $user = $request->user();

        $application = $applications->submit(
            [
                'contact_name' => $request->string('contact_name')->trim()->toString(),
                'business_name' => $this->optional($request, 'business_name'),
                'email' => $this->optional($request, 'email'),
                'phone' => $this->phone($numbers, $request->string('phone')->toString()),
                'interested_in' => $this->optional($request, 'interested_in'),
                'brand_id' => $request->filled('brand_id') ? $request->integer('brand_id') : null,
                'message' => $this->optional($request, 'message'),
            ],
            [
                'attachment' => $this->uploads($request, 'attachments'),
            ],
            $user instanceof User ? $user : null,
            $this->ipHash($request->ip()),
            $request->productIds(),
        );

        return response()->json([
            'data' => ['id' => $application->id, 'message' => 'Thank you. We have received your request and will be in touch.'],
        ], Response::HTTP_CREATED);
    }

    protected function optional(StoreBusinessApplicationRequest $request, string $key): ?string
    {
        return $request->filled($key) ? $request->string($key)->trim()->toString() : null;
    }

    /**
     * As +8801XXXXXXXXX, so the same number typed two ways is still one
     * applicant.
     */
    protected function phone(IdentifierNormalizer $numbers, string $input): string
    {
        return $numbers->normalize($input)->value ?? $input;
    }

    /**
     * @return list<UploadedFile>
     */
    protected function uploads(StoreBusinessApplicationRequest $request, string $key): array
    {
        $files = $request->file($key);
        $files = is_array($files) ? $files : [$files];

        return array_values(array_filter($files, static fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /**
     * Hashed, not stored, as for the contact form: enough to spot one address
     * flooding the form, without keeping anybody's IP address.
     */
    protected function ipHash(?string $ip): ?string
    {
        return $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
