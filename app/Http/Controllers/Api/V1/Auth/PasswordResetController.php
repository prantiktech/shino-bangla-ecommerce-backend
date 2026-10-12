<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\ActivityLogName;
use App\Enums\OtpPurpose;
use App\Exceptions\ApiException;
use App\Exceptions\OtpInvalidException;
use App\Http\Controllers\Api\V1\Auth\Concerns\StartsSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ForgotPasswordRequest;
use App\Http\Requests\Api\V1\Auth\ResetPasswordRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccountRegistrar;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Auth\OtpService;
use App\Services\Auth\PasswordRules;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Resetting a forgotten password with a code sent by email or SMS.
 */
class PasswordResetController extends Controller
{
    use StartsSessions;

    public function __construct(
        protected OtpService $otp,
        protected IdentifierNormalizer $normalizer,
        protected AuditLogger $audit,
    ) {}

    /**
     * Send a reset code to an email address or mobile number.
     *
     * The response is identical whether or not the address is registered.
     * Telling the caller "no such user" here would turn this endpoint into a
     * free membership oracle for the whole customer list.
     */
    public function sendCode(ForgotPasswordRequest $request): JsonResponse
    {
        $identifier = $this->identifier($request);

        $this->otp->throttle($identifier);

        $user = $this->normalizer->findUser($identifier);

        if ($user !== null && $user->isActive()) {
            $this->otp->send(OtpPurpose::PasswordReset, $identifier, $user);
        }

        return $this->codeSent(
            $identifier,
            'If that belongs to an account, a reset code is on its way.',
            $this->otp->ttlMinutes(),
        );
    }

    /**
     * Set a new password using the code.
     *
     * Every signed-in device is signed out: a reset is the recovery path after
     * a compromise, so every outstanding token dies with the old password.
     * Receiving the code also proves the address or number, so an account that
     * was never verified is verified by this.
     */
    public function reset(ResetPasswordRequest $request, AccountRegistrar $registrar): JsonResponse
    {
        $identifier = $this->identifier($request);

        try {
            $this->otp->verify(OtpPurpose::PasswordReset, $identifier, $request->string('code')->toString());
        } catch (ApiException $exception) {
            $this->audit->record(
                ActivityLogName::Security,
                'otp_failed',
                'Entered a wrong or expired password reset code',
                properties: ['login' => $identifier->masked(), 'reason' => $exception->errorCode()->value],
            );

            throw $exception;
        }

        $user = $this->normalizer->findUser($identifier) ?? throw new OtpInvalidException;

        // Only now, with the code proven, may the answer depend on the account:
        // a staff account must still meet the staff policy.
        Validator::make(
            ['password' => $request->string('password')->toString()],
            ['password' => PasswordRules::for($user)],
        )->validate();

        DB::transaction(function () use ($user, $request, $registrar, $identifier): void {
            $user->forceFill([
                'password' => $request->string('password')->toString(),
                'remember_token' => Str::random(60),
            ])->save();

            $user->tokens()->delete();

            $registrar->markVerified($user, $identifier->channel);
        });

        event(new PasswordReset($user));

        $this->audit->record(ActivityLogName::Account, 'password_reset', 'Reset their password', subject: $user, causer: $user);

        return response()->json([
            'message' => 'Your password has been reset. Please sign in again.',
        ]);
    }
}
