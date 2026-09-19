<?php

namespace App\Services\Auth;

/**
 * Who a verified Google token belongs to. `subject` is Google's permanent id
 * for the person; the email can change, the subject never does.
 */
final readonly class GoogleIdentity
{
    public function __construct(
        public string $subject,
        public string $email,
        public string $name,
        public ?string $avatarUrl,
    ) {}
}
