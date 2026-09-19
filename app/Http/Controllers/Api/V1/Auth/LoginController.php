<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\ActivityLogName;
use App\Enums\OtpPurpose;
use App\Exceptions\AccountInactiveException;
use App\Exceptions\AccountNotVerifiedException;
use App\Exceptions\OtpCooldownException;
use App\Http\Controllers\Api\V1\Auth\Concerns\StartsSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    use StartsSessions;

    /**
     * A valid bcrypt hash of a value nobody knows.
     *
     * An unknown address is still checked against this, so that answering
     * "no such user" costs the same wall clock time as answering "wrong
     * password". Without it, response timing alone reveals which addresses are
     * registered. Accounts created through Google, which have no password,
     * are checked against it too.
     */
    private const string DUMMY_HASH = '$2y$12$pEgAQkPsB91HiWr3IksUa.DxiOnXrSkMnrv17Jv96NMZdDTjxPzoG';

    /**
     * Exchange an email address or mobile number and password for a bearer
     * token.
     *
     * An account that never verified its contact details answers `403
     * ACCOUNT_NOT_VERIFIED` - only once the password is right - and a fresh
     * code is sent; finish with `POST /auth/otp/verify`.
     *
     * @throws ValidationException|AccountInactiveException|AccountNotVerifiedException
     */
    public function __invoke(
        LoginRequest $request,
        IdentifierNormalizer $normalizer,
        OtpService $otp,
        AuditLogger $audit,
    ): JsonResponse {
        $identifier = $normalizer->normalize($request->string('login')->toString());
        $user = $identifier === null ? null : $normalizer->findUser($identifier);

        // Always run the hash comparison, even for an unknown address, so that
        // both outcomes take the same time.
        $passwordMatches = Hash::check(
            $request->string('password')->toString(),
            $user->password ?? self::DUMMY_HASH,
        );

        if ($identifier === null || $user === null || $user->password === null || ! $passwordMatches) {
            Log::info('Failed login attempt.', ['login' => $identifier?->masked(), 'ip' => $request->ip()]);

            $audit->record(
                ActivityLogName::Security,
                'login_failed',
                'Failed sign-in attempt',
                subject: $user,
                properties: ['login' => $identifier?->masked()],
            );

            // One message for both "no such account" and "wrong password", so a
            // caller cannot enumerate registered addresses.
            throw ValidationException::withMessages([
                'login' => [__('auth.failed')],
            ]);
        }

        if (! $user->isActive()) {
            throw new AccountInactiveException;
        }

        if (! $user->hasVerifiedContact()) {
            try {
                $otp->throttle($identifier);
                $otp->send(OtpPurpose::Verify, $identifier, $user);
            } catch (OtpCooldownException) {
                // The code sent moments ago is still valid.
            }

            throw new AccountNotVerifiedException;
        }

        return $this->startSession($user, $request->string('device_name')->toString());
    }
}
