<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivityLogName;
use App\Enums\OtpPurpose;
use App\Events\ContactVerified;
use App\Http\Controllers\Api\V1\Auth\Concerns\StartsSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ChangeContactRequest;
use App\Http\Requests\Api\V1\VerifyContactChangeRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\Identifier;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adding or changing the signed-in user's email address or mobile number.
 *
 * The new one only replaces the old once a code sent to it has been entered,
 * so an account can never end up pointing at an address its owner cannot
 * receive at - which would lock them out of password resets.
 */
class ContactController extends Controller
{
    use StartsSessions;

    public function __construct(
        protected OtpService $otp,
        protected AuditLogger $audit,
    ) {}

    /**
     * Send a code to a new email address or mobile number.
     *
     * Sending an email replaces the account's email; sending a number replaces
     * its phone. Nothing changes until `POST /me/contact/verify`.
     */
    public function store(ChangeContactRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $identifier = $this->identifier($request);

        $this->ensureAvailable($user, $identifier);

        $this->otp->throttle($identifier);
        $this->otp->send(OtpPurpose::ContactChange, $identifier, $user);

        return $this->codeSent($identifier, 'We have sent a code to confirm it.', $this->otp->ttlMinutes());
    }

    /**
     * Confirm the new email address or mobile number with its code, and switch
     * the account over to it.
     */
    public function verify(VerifyContactChangeRequest $request): UserResource
    {
        $user = $this->authenticatedUser($request);
        $identifier = $this->identifier($request);

        $this->otp->verify(OtpPurpose::ContactChange, $identifier, $request->string('code')->toString(), $user);

        $changes = DB::transaction(function () use ($user, $identifier): array {
            // Checked again: someone else may have claimed it while the code
            // was in flight.
            $this->ensureAvailable($user, $identifier);

            $old = [$identifier->column() => $user->getAttribute($identifier->column())];

            $user->forceFill([
                $identifier->column() => $identifier->value,
                $identifier->verifiedAtColumn() => now(),
            ])->save();

            return ['old' => $old, 'attributes' => [$identifier->column() => $identifier->value]];
        });

        event(new ContactVerified($user, $identifier->channel));

        $this->audit->record(
            ActivityLogName::Account,
            'contact_changed',
            "Changed their {$identifier->channel->value}",
            subject: $user,
            changes: $changes,
            causer: $user,
        );

        return new UserResource($user->load('roles.permissions'));
    }

    /**
     * @throws ValidationException
     */
    protected function ensureAvailable(User $user, Identifier $identifier): void
    {
        if ($user->getAttribute($identifier->column()) === $identifier->value) {
            throw ValidationException::withMessages([
                'login' => ['This is already your '.($identifier->isEmail() ? 'email address.' : 'mobile number.')],
            ]);
        }

        $taken = User::query()
            ->where($identifier->column(), $identifier->value)
            ->whereKeyNot($user->getKey())
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'login' => ['Another account already uses this.'],
            ]);
        }
    }
}
