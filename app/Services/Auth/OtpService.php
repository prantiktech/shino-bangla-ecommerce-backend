<?php

namespace App\Services\Auth;

use App\Enums\OtpPurpose;
use App\Exceptions\OtpAttemptsExceededException;
use App\Exceptions\OtpCooldownException;
use App\Exceptions\OtpExpiredException;
use App\Exceptions\OtpInvalidException;
use App\Models\OtpCode;
use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Issues and checks six digit one-time codes.
 *
 * The safety of a six digit code rests on three limits working together:
 * a short lifetime, a small number of guesses per code, and a cap on how often
 * new codes can be requested. Remove any one of them and the code can be
 * brute forced.
 */
class OtpService
{
    /**
     * Claim the right to send a code to this address or number, or refuse with
     * the seconds to wait.
     *
     * Call this before looking the account up, and for every request whether
     * or not an account exists: the limit then says nothing about which
     * addresses are registered.
     *
     * @throws OtpCooldownException
     */
    public function throttle(Identifier $identifier): void
    {
        $cooldownKey = 'otp-cooldown:'.$identifier->value;
        $hourlyKey = 'otp-hourly:'.$identifier->value;

        foreach ([$cooldownKey => 1, $hourlyKey => $this->maxPerHour()] as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                throw new OtpCooldownException(max(1, RateLimiter::availableIn($key)));
            }
        }

        RateLimiter::hit($cooldownKey, $this->resendSeconds());
        RateLimiter::hit($hourlyKey, 3600);
    }

    /**
     * Issue a new code and send it. Any earlier unused code for the same
     * purpose and destination stops working, so only the latest message is
     * ever valid.
     */
    public function send(OtpPurpose $purpose, Identifier $identifier, ?User $user = null): void
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($purpose, $identifier, $user, $code): void {
            $this->activeCodes($purpose, $identifier)->update(['consumed_at' => now()]);

            OtpCode::query()->create([
                'purpose' => $purpose,
                'destination' => $identifier->value,
                'code_hash' => $this->hash($purpose, $identifier, $code),
                'user_id' => $user?->getKey(),
                'expires_at' => now()->addMinutes($this->ttlMinutes()),
            ]);

            Notification::route($identifier->isEmail() ? 'mail' : 'sms', $identifier->value)
                ->notify(new OneTimeCodeNotification($code, $purpose, $identifier->channel, $this->ttlMinutes()));
        });
    }

    /**
     * Check a code and use it up.
     *
     * When `$user` is given the code must also have been issued to that
     * account, which is what stops one signed-in user confirming a contact
     * change started by another.
     *
     * @throws OtpInvalidException|OtpExpiredException|OtpAttemptsExceededException
     */
    public function verify(OtpPurpose $purpose, Identifier $identifier, string $code, ?User $user = null): void
    {
        $outcome = DB::transaction(function () use ($purpose, $identifier, $code, $user): string {
            $otp = $this->activeCodes($purpose, $identifier)
                ->when($user !== null, fn ($query) => $query->where('user_id', $user?->getKey()))
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($otp === null) {
                return 'invalid';
            }

            if ($otp->expires_at->isPast()) {
                $otp->forceFill(['consumed_at' => now()])->save();

                return 'expired';
            }

            if (hash_equals($otp->code_hash, $this->hash($purpose, $identifier, $code))) {
                $otp->forceFill(['consumed_at' => now()])->save();

                return 'valid';
            }

            // The failed attempt is committed before the error is raised, so a
            // guesser cannot undo the count by making the request fail.
            $otp->attempts++;

            if ($otp->attempts >= $this->maxAttempts()) {
                $otp->consumed_at = now();
                $otp->save();

                return 'exhausted';
            }

            $otp->save();

            return 'invalid';
        });

        match ($outcome) {
            'valid' => null,
            'expired' => throw new OtpExpiredException,
            'exhausted' => throw new OtpAttemptsExceededException,
            default => throw new OtpInvalidException,
        };
    }

    public function ttlMinutes(): int
    {
        return max(1, (int) config('security.otp.ttl_minutes'));
    }

    /**
     * @return Builder<OtpCode>
     */
    protected function activeCodes(OtpPurpose $purpose, Identifier $identifier): Builder
    {
        return OtpCode::query()
            ->where('destination', $identifier->value)
            ->where('purpose', $purpose->value)
            ->whereNull('consumed_at');
    }

    /**
     * Keyed with the application key, and bound to the purpose and
     * destination, so a stolen row cannot be reversed by hashing the million
     * possible codes, nor reused for another purpose or address.
     */
    protected function hash(OtpPurpose $purpose, Identifier $identifier, string $code): string
    {
        return hash_hmac('sha256', "{$purpose->value}|{$identifier->value}|{$code}", (string) config('app.key'));
    }

    protected function maxAttempts(): int
    {
        return max(1, (int) config('security.otp.max_attempts'));
    }

    protected function resendSeconds(): int
    {
        return max(1, (int) config('security.otp.resend_seconds'));
    }

    protected function maxPerHour(): int
    {
        return max(1, (int) config('security.otp.max_per_hour'));
    }
}
