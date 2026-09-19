<?php

namespace App\Services\Auth;

use App\Enums\AccountType;
use App\Enums\ContactChannel;
use App\Enums\RoleName;
use App\Events\ContactVerified;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates shopper accounts and marks their contact details verified.
 *
 * Kept apart from the controllers so that a second way of signing up - a
 * business account, later - can reuse the same steps with a different account
 * type, rather than growing a copy of them.
 */
class AccountRegistrar
{
    /**
     * Create an account that cannot be used until its email or phone number is
     * verified.
     *
     * If the identifier already belongs to an account that was never
     * verified, that account is taken over instead of refusing the sign-up:
     * whoever created it could not prove the address was theirs, and refusing
     * would let anyone lock a stranger out of registering by getting there
     * first. Its password and name are replaced, and any sessions it had are
     * ended.
     *
     * @throws ValidationException when the identifier belongs to a verified account
     */
    public function registerUnverified(
        Identifier $identifier,
        string $name,
        string $password,
        AccountType $accountType = AccountType::Retail,
    ): User {
        return DB::transaction(function () use ($identifier, $name, $password, $accountType): User {
            $user = User::query()
                ->where($identifier->column(), $identifier->value)
                ->lockForUpdate()
                ->first();

            if ($user !== null && $user->hasVerifiedContact()) {
                throw ValidationException::withMessages([
                    'login' => ['An account with this email address or phone number already exists.'],
                ]);
            }

            if ($user !== null) {
                $user->forceFill(['name' => $name, 'password' => $password])->save();
                $user->tokens()->delete();

                return $user;
            }

            $user = new User;
            $user->forceFill([
                'name' => $name,
                $identifier->column() => $identifier->value,
                'password' => $password,
                'account_type' => $accountType,
            ])->save();

            $user->assignRole(RoleName::Customer->value);

            return $user;
        });
    }

    /**
     * Record that the account owns this email address or phone number.
     */
    public function markVerified(User $user, ContactChannel $channel): void
    {
        $column = $channel === ContactChannel::Email ? 'email_verified_at' : 'phone_verified_at';

        if ($user->getAttribute($column) !== null) {
            return;
        }

        $user->forceFill([$column => now()])->save();

        event(new ContactVerified($user, $channel));
    }
}
