<?php

namespace App\Services\Auth;

use App\Enums\ContactChannel;
use App\Enums\RoleName;
use App\Events\ContactVerified;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Finds or creates the account a Google sign-in belongs to.
 *
 * Google has verified the email address, so a sign-in can safely join an
 * existing account with that address rather than creating a duplicate.
 */
class GoogleAccountLinker
{
    public function __construct(protected AccountRegistrar $registrar) {}

    public function resolve(GoogleIdentity $identity): User
    {
        return DB::transaction(function () use ($identity): User {
            $user = User::query()->where('google_id', $identity->subject)->first();

            if ($user !== null) {
                return $user;
            }

            $user = User::query()->where('email', $identity->email)->lockForUpdate()->first();

            if ($user === null) {
                return $this->create($identity);
            }

            // An account holding this address that never proved it owns it may
            // have been set up in advance by someone else, waiting for the real
            // owner to sign in with Google and inherit a password the attacker
            // knows. So that password, and any sessions, are wiped before the
            // account is handed to the verified owner.
            if ($user->email_verified_at === null) {
                $user->forceFill(['password' => null])->save();
                $user->tokens()->delete();
            }

            $user->forceFill([
                'google_id' => $identity->subject,
                'avatar_url' => $user->avatar_url ?? $identity->avatarUrl,
            ])->save();

            $this->registrar->markVerified($user, ContactChannel::Email);

            return $user;
        });
    }

    /**
     * A new account with no password: it signs in through Google, and can set
     * a password later from the account page if it wants one.
     */
    protected function create(GoogleIdentity $identity): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $identity->name,
            'email' => $identity->email,
            'email_verified_at' => now(),
            'password' => null,
            'google_id' => $identity->subject,
            'avatar_url' => $identity->avatarUrl,
        ])->save();

        $user->assignRole(RoleName::Customer->value);

        event(new ContactVerified($user, ContactChannel::Email));

        return $user;
    }
}
