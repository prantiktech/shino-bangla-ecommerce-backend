<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\ActivityLogName;
use App\Enums\OtpPurpose;
use App\Exceptions\OtpCooldownException;
use App\Http\Controllers\Api\V1\Auth\Concerns\StartsSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccountRegistrar;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;

class RegisterController extends Controller
{
    use StartsSessions;

    /**
     * Register a shopper account with an email address or mobile number.
     *
     * Answers `202`: a six digit code is sent to the address or number, and
     * the account can be used once `POST /auth/otp/verify` confirms it. That
     * call returns the token.
     *
     * Staff accounts are never self service: they are created from the back
     * office by someone holding `staff.create`. Everyone who signs up here gets
     * the customer role, which carries no permissions at all.
     */
    public function __invoke(
        RegisterRequest $request,
        AccountRegistrar $registrar,
        OtpService $otp,
        AuditLogger $audit,
    ): JsonResponse {
        $identifier = $this->identifier($request);

        $user = $registrar->registerUnverified(
            $identifier,
            $request->string('name')->toString(),
            $request->string('password')->toString(),
        );

        try {
            $otp->throttle($identifier);
            $otp->send(OtpPurpose::Verify, $identifier, $user);
        } catch (OtpCooldownException) {
            // A code went out moments ago and is still valid; registering again
            // must not become a way to send unlimited messages.
        }

        $audit->record(ActivityLogName::Account, 'registered', 'Registered an account', subject: $user, causer: $user);

        return $this->codeSent($identifier, 'We have sent you a code to verify your account.', $otp->ttlMinutes());
    }
}
