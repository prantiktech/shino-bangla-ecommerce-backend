<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\ActivityLogName;
use App\Enums\OtpPurpose;
use App\Exceptions\AccountInactiveException;
use App\Exceptions\ApiException;
use App\Exceptions\OtpInvalidException;
use App\Http\Controllers\Api\V1\Auth\Concerns\StartsSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ResendOtpRequest;
use App\Http\Requests\Api\V1\Auth\VerifyOtpRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccountRegistrar;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;

/**
 * Verifying a new account with the code sent to it.
 */
class OtpController extends Controller
{
    use StartsSessions;

    public function __construct(
        protected OtpService $otp,
        protected IdentifierNormalizer $normalizer,
        protected AuditLogger $audit,
    ) {}

    /**
     * Confirm an account with the code sent after registering, and sign in.
     *
     * A wrong code answers `422 OTP_INVALID`; after five wrong guesses the code
     * is void (`OTP_ATTEMPTS_EXCEEDED`) and a new one must be requested. An
     * expired code answers `OTP_EXPIRED`.
     *
     * @throws ApiException|AccountInactiveException
     */
    public function verify(VerifyOtpRequest $request, AccountRegistrar $registrar): JsonResponse
    {
        $identifier = $this->identifier($request);

        try {
            $this->otp->verify(OtpPurpose::Verify, $identifier, $request->string('code')->toString());
        } catch (ApiException $exception) {
            $this->audit->record(
                ActivityLogName::Security,
                'otp_failed',
                'Entered a wrong or expired verification code',
                properties: ['login' => $identifier->masked(), 'reason' => $exception->errorCode()->value],
            );

            throw $exception;
        }

        $user = $this->normalizer->findUser($identifier) ?? throw new OtpInvalidException;

        $registrar->markVerified($user, $identifier->channel);

        $this->audit->record(ActivityLogName::Account, 'verified', "Verified their {$identifier->channel->value}", subject: $user, causer: $user);

        return $this->startSession($user, $request->string('device_name')->toString());
    }

    /**
     * Send a new code, for verifying an account (`purpose=verify`, the
     * default) or for resetting a password (`purpose=password_reset`).
     *
     * Always answers `202` with the same body, whether or not the account
     * exists. `429 OTP_COOLDOWN` with `Retry-After` means a code went to this
     * address or number moments ago.
     */
    public function resend(ResendOtpRequest $request): JsonResponse
    {
        $identifier = $this->identifier($request);
        $purpose = OtpPurpose::from($request->string('purpose', OtpPurpose::Verify->value)->toString());

        $this->otp->throttle($identifier);

        $user = $this->normalizer->findUser($identifier);

        $shouldSend = $user !== null && $user->isActive() && match ($purpose) {
            OtpPurpose::Verify => $user->getAttribute($identifier->verifiedAtColumn()) === null,
            default => true,
        };

        if ($shouldSend) {
            $this->otp->send($purpose, $identifier, $user);
        }

        return $this->codeSent($identifier, 'If an account needs it, a new code is on its way.', $this->otp->ttlMinutes());
    }
}
