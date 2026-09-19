<?php

namespace App\Services\Auth;

use App\Enums\ContactChannel;

/**
 * An email address or mobile number, already normalised: lower-cased email,
 * or a phone number in +8801XXXXXXXXX form.
 */
final readonly class Identifier
{
    public function __construct(
        public ContactChannel $channel,
        public string $value,
    ) {}

    public function isEmail(): bool
    {
        return $this->channel === ContactChannel::Email;
    }

    /**
     * The `users` column this identifier is stored in.
     */
    public function column(): string
    {
        return $this->isEmail() ? 'email' : 'phone';
    }

    /**
     * The column recording when it was verified.
     */
    public function verifiedAtColumn(): string
    {
        return $this->isEmail() ? 'email_verified_at' : 'phone_verified_at';
    }

    /**
     * A partly hidden form for showing back to the user - enough for them to
     * recognise where the code went, not enough to harvest.
     *
     * ra****@gmail.com, +88017*****678
     */
    public function masked(): string
    {
        if ($this->isEmail()) {
            [$local, $domain] = explode('@', $this->value, 2);
            $visible = mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1)));

            return $visible.str_repeat('*', max(1, mb_strlen($local) - mb_strlen($visible))).'@'.$domain;
        }

        return substr($this->value, 0, 6).str_repeat('*', strlen($this->value) - 9).substr($this->value, -3);
    }
}
