<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\OtpPurpose;
use App\Enums\SettingKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\SendOrderPhoneCodeRequest;
use App\Services\Auth\OtpService;
use App\Services\Fraud\OrderGuard;
use App\Services\Settings\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends the code that proves an order's mobile number, when the shop asks
 * for one.
 */
class OrderPhoneCodeController extends Controller
{
    /**
     * Send a code to the number the order will be placed with. The checkout
     * then sends it back as `phone_code`.
     *
     * Only needed while `order_phone_verification` is on (the public settings
     * say so); otherwise nothing is sent. The usual code limits apply: one a
     * minute, five an hour per number.
     */
    public function store(
        SendOrderPhoneCodeRequest $request,
        OrderGuard $guard,
        OtpService $otp,
        SettingsRepository $settings,
    ): JsonResponse {
        if (! $settings->boolean(SettingKey::OrderPhoneVerification)) {
            return response()->json([
                'data' => ['required' => false, 'message' => 'This shop does not ask for a code. Place the order directly.'],
            ]);
        }

        $identifier = $guard->identifierFor($request->string('phone')->toString());

        if ($identifier === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'That is not a Bangladeshi mobile number.');
        }

        $otp->throttle($identifier);
        $otp->send(OtpPurpose::OrderVerification, $identifier);

        return response()->json([
            'data' => [
                'required' => true,
                'message' => 'We have sent a code to '.$identifier->masked().'.',
                'expires_in_minutes' => $otp->ttlMinutes(),
            ],
        ], Response::HTTP_ACCEPTED);
    }
}
