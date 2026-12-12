<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\CsrfTokenManager;

/**
 * Session-bound synchronizer tokens, one per purpose.
 *
 * A token is 256 bits from `random_bytes` and is compared with `hash_equals`, so a comparison cannot
 * leak the expected value's length or prefix through timing. **The purpose is part of the key**: a
 * token minted for the login form is not accepted on the settings form, which stops a form that
 * reflects its own token from being replayed elsewhere.
 *
 * Tokens are per session, so logging in (which rotates the session id) invalidates the anonymous
 * session's tokens — that is the desired behaviour, and the new session mints new ones.
 */
final class SessionCsrfTokenManager implements CsrfTokenManager
{
    public function __construct(
        private readonly CsrfTokenStore $store,
    ) {
    }

    public function token(string $sessionId, string $purpose = 'default'): string
    {
        $existing = $this->store->find($sessionId, $purpose);

        if ($existing !== null && $existing !== '') {
            return $existing;
        }

        return $this->rotate($sessionId, $purpose);
    }

    public function verify(string $sessionId, string $submittedToken, string $purpose = 'default'): bool
    {
        if ($submittedToken === '') {
            return false;
        }

        $expected = $this->store->find($sessionId, $purpose);

        if ($expected === null || $expected === '') {
            // No token was ever issued for this session: fail closed rather than accept "nothing
            // equals nothing".
            return false;
        }

        return hash_equals($expected, $submittedToken);
    }

    public function rotate(string $sessionId, string $purpose = 'default'): string
    {
        $token = bin2hex(random_bytes(32));

        $this->store->save($sessionId, $purpose, $token);

        return $token;
    }

    /**
     * Drop every purpose's token for a session, after a rotation of the session id.
     */
    public function forget(string $sessionId): void
    {
        $this->store->forget($sessionId);
    }
}
