<?php

namespace App\Services\Auth;

use App\Exceptions\SocialTokenInvalidException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Verifies a Google ID token and returns who it belongs to.
 *
 * The check that matters most is the audience. A Google token proves who the
 * user is to the application it was issued for; accepting tokens issued for
 * any other application would let that application's operator sign in to this
 * store as any of its users. So the token must name this store's client id.
 *
 * Google's tokeninfo endpoint checks the signature and expiry; the claims are
 * then checked here.
 */
class GoogleIdTokenVerifier
{
    protected const string TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    /** @var list<string> */
    protected const array ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * @throws SocialTokenInvalidException
     */
    public function verify(string $idToken): GoogleIdentity
    {
        $clientId = config('services.google.client_id');

        if (! is_string($clientId) || $clientId === '') {
            throw new ServiceUnavailableHttpException(null, 'Google sign-in is not configured.');
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get(self::TOKENINFO_URL, ['id_token' => $idToken]);
        } catch (ConnectionException) {
            throw new ServiceUnavailableHttpException(null, 'Google could not be reached. Please try again.');
        }

        $claims = $response->json();

        if (! $response->successful() || ! is_array($claims)) {
            throw new SocialTokenInvalidException;
        }

        $valid = ($claims['aud'] ?? null) === $clientId
            && in_array($claims['iss'] ?? null, self::ISSUERS, true)
            && is_numeric($claims['exp'] ?? null) && (int) $claims['exp'] > time()
            && is_string($claims['sub'] ?? null) && $claims['sub'] !== ''
            && is_string($claims['email'] ?? null)
            // tokeninfo reports this as the string "true".
            && in_array($claims['email_verified'] ?? null, [true, 'true'], true);

        if (! $valid) {
            throw new SocialTokenInvalidException;
        }

        return new GoogleIdentity(
            subject: $claims['sub'],
            email: strtolower($claims['email']),
            name: is_string($claims['name'] ?? null) && $claims['name'] !== '' ? $claims['name'] : Str::before($claims['email'], '@'),
            avatarUrl: is_string($claims['picture'] ?? null) ? $claims['picture'] : null,
        );
    }
}
