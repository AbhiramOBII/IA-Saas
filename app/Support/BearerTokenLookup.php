<?php

namespace App\Support;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Throwable;

/**
 * Finds the stored token behind a bearer token, including revoked ones.
 *
 * Passport's guard rejects a revoked token without saying whose it was. This
 * checks the signature and expiry only, so it must never be used to grant
 * access: callers have to look at $token->revoked themselves.
 */
class BearerTokenLookup
{
    public function find(?string $jwt): ?Token
    {
        if (! $jwt) {
            return null;
        }

        $key = $this->publicKey();

        try {
            $id = JWT::decode($jwt, new Key($key, 'RS256'))->jti ?? null;
        } catch (Throwable) {
            return null; // malformed, forged or expired
        }

        return is_string($id) ? Passport::token()->newQuery()->find($id) : null;
    }

    private function publicKey(): string
    {
        // Same source as Passport: PASSPORT_PUBLIC_KEY, or the key file
        $key = str_replace('\\n', "\n", (string) config('passport.public_key'));

        return $key !== '' ? $key : file_get_contents(Passport::keyPath('oauth-public.key'));
    }
}
