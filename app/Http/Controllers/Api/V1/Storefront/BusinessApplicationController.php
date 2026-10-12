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
 * The public business application form. Anyone may send one; a signed-in
 * customer's application is linked to their account.
 */
class BusinessApplicationController extends Controller
{
    /**
     * Apply to buy wholesale, with the trade licence and national ID.
     *
     * Refused with `BUSINESS_APPLICATION_EXISTS` while an earlier application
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
                'business_name' => $request->string('business_name')->trim()->toString(),
                'business_type' => $request->string('business_type')->toString(),
                'trade_license_number' => $request->string('trade_license_number')->trim()->toString(),
                'bin_tin' => $this->optional($request, 'bin_tin'),
                'business_address' => $request->string('business_address')->trim()->toString(),
                'district_id' => $request->integer('district_id'),
                'interested_in' => $this->optional($request, 'interested_in'),
                'contact_name' => $request->string('contact_name')->trim()->toString(),
                'designation' => $this->optional($request, 'designation'),
                'phone' => $this->phone($numbers, $request->string('phone')->toString()),
                'email' => $this->optional($request, 'email'),
                'alternate_phone' => $request->filled('alternate_phone') ? $this->phone($numbers, $request->string('alternate_phone')->toString()) : null,
                'message' => $this->optional($request, 'message'),
            ],
            [
                'trade_license' => $this->uploads($request, 'trade_license'),
                'nid_front' => $this->uploads($request, 'nid_front'),
                'nid_back' => $this->uploads($request, 'nid_back'),
            ],
            $user instanceof User ? $user : null,
            $this->ipHash($request->ip()),
        );

        return response()->json([
            'data' => ['id' => $application->id, 'message' => 'Thank you. We have received your application and will be in touch.'],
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
