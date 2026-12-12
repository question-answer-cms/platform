<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\RateLimiter;

/**
 * Completes a login that is waiting for its second factor.
 *
 * The session is in `pending_mfa` and may reach only the MFA and logout routes. Three rules:
 *
 * 1. **Only a pending session may be elevated.** An authenticated session that arrives here is a
 *    bypass attempt — the caller was trying to skip the second factor — and is refused rather than
 *    helped.
 * 2. **A recovery code is as good as a TOTP code**, and just as single-use.
 * 3. **Repeated failures end the pending session.** Leaving it alive lets an attacker keep guessing;
 *    ending it forces a fresh password check, which is rate-limited separately.
 *
 * The failure counter is the shared rate limiter, keyed by session, so a restart of the process does
 * not reset it.
 */
final class PendingMfaLogin
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly MfaService $mfa,
        private readonly RateLimiter $limiter,
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 900,
    ) {
    }

    /**
     * @return bool True when the session is now authenticated.
     */
    public function attempt(string $sessionId, string $code): bool
    {
        $session = $this->sessions->load($sessionId);

        if ($session === null) {
            return false;
        }

        $state = (string) ($session['state'] ?? '');

        if ($state !== SessionManager::STATE_PENDING_MFA) {
            // Authenticated, or in a state this class does not know: refuse. Elevating here would let
            // a caller re-enter the login flow to skip the check.
            return false;
        }

        $key = 'mfa:session:' . $sessionId;
        $limit = $this->limiter->hit($key, $this->maxAttempts, $this->windowSeconds);

        if (!$limit['allowed']) {
            $this->sessions->logout($sessionId);

            return false;
        }

        $userId = (string) ($session['user_id'] ?? '');

        if ($userId === '') {
            $this->sessions->logout($sessionId);

            return false;
        }

        $accepted = $this->mfa->verifyCode($userId, $code)
            || $this->mfa->verifyRecoveryCode($userId, $code);

        if (!$accepted) {
            return false;
        }

        $this->limiter->reset($key);

        // The session id rotates on elevation, so a token captured before the second factor is spent.
        return $this->sessions->elevate($sessionId) !== null;
    }
}
