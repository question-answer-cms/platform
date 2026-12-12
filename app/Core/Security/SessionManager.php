<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Auth\SessionStore;

/**
 * The three-state session machine: anonymous, pending MFA, authenticated.
 *
 * Two rules carry the security weight:
 *
 * 1. **The ID is regenerated on login and on any privilege change.** A session ID that exists before
 *    authentication and survives it is the classic fixation hole: an attacker who plants an ID waits
 *    for the victim to log in and then uses the same ID. Regeneration retires the planted ID at the
 *    only moment it would have become useful.
 * 2. **A `pending_mfa` session reaches only the MFA and logout routes.** Half-authenticated is not
 *    authenticated; treating it as authenticated for "just the account page" is how the second
 *    factor becomes optional.
 *
 * Login does **not** extend the absolute deadline. A session created at 09:00 still dies at its
 * absolute expiry even if the user logs in at 17:00, because the absolute bound exists to stop a
 * session living forever — extending it on login would defeat exactly that.
 *
 * An unrecognised state fails closed: `mayReach()` returns false for anything it does not know.
 */
final class SessionManager
{
    public const STATE_PENDING_MFA = 'pending_mfa';

    public const STATE_AUTHENTICATED = 'authenticated';

    /**
     * The only route groups a pending-MFA session may reach.
     *
     * @var list<string>
     */
    public const PENDING_MFA_ROUTES = ['mfa', 'logout'];

    /**
     * @param callable(): int|null $clock
     */
    public function __construct(
        private readonly SessionStore $store,
        private readonly int $idleSeconds = 1800,
        private readonly int $absoluteSeconds = 43200,
        private mixed $clock = null,
    ) {
    }

    /**
     * Start a session. Authentication is not implied: the default state is pending MFA.
     *
     * @return array{session_id: string, session: array<string, mixed>}
     */
    public function create(
        string $userId,
        string $state = self::STATE_PENDING_MFA,
        ?string $deviceSummary = null,
    ): array {
        $sessionId = $this->newSessionId();
        $now = $this->now();

        $session = [
            'user_id' => $userId,
            'state' => $state,
            'device_summary' => $deviceSummary,
            'created_at' => $now,
        ];

        $this->store->write($sessionId, $session, $now + $this->idleSeconds, $now + $this->absoluteSeconds);

        return ['session_id' => $sessionId, 'session' => $session];
    }

    /**
     * @return array<string, mixed>|null Null when absent, expired, or unreadable.
     */
    public function load(string $sessionId): ?array
    {
        return $this->store->read($sessionId);
    }

    /**
     * Complete authentication: regenerate the ID and mark the session authenticated.
     *
     * @return string|null The new session ID, or null when the session is gone.
     */
    public function login(string $sessionId): ?string
    {
        return $this->regenerate($sessionId, self::STATE_AUTHENTICATED);
    }

    /**
     * Regenerate after a privilege change, keeping the current state.
     *
     * @return string|null
     */
    public function elevate(string $sessionId): ?string
    {
        return $this->regenerate($sessionId, null);
    }

    /**
     * Extend the idle deadline without changing the absolute one.
     */
    public function touch(string $sessionId): bool
    {
        $session = $this->load($sessionId);

        if ($session === null) {
            return false;
        }

        $this->store->write(
            $sessionId,
            $session,
            $this->now() + $this->idleSeconds,
            (int) ($session['absolute_expires_at'] ?? $this->now() + $this->absoluteSeconds)
        );

        return true;
    }

    public function logout(string $sessionId): void
    {
        $this->store->destroy($sessionId);
    }

    /**
     * Sign out every other device for this user, keeping the current session.
     *
     * @return int How many sessions were revoked.
     */
    public function signOutOtherDevices(string $userId, string $currentSessionId): int
    {
        return $this->store->revokeForUser($userId, $currentSessionId);
    }

    /**
     * @param array<string, mixed> $session
     */
    public function mayReach(array $session, string $routeGroup): bool
    {
        $state = (string) ($session['state'] ?? '');

        if ($state === self::STATE_AUTHENTICATED) {
            return true;
        }

        if ($state === self::STATE_PENDING_MFA) {
            return in_array($routeGroup, self::PENDING_MFA_ROUTES, true);
        }

        // Unknown state: refuse rather than guess.
        return false;
    }

    /**
     * @param array<string, mixed> $session
     */
    public function isAuthenticated(array $session): bool
    {
        return ($session['state'] ?? null) === self::STATE_AUTHENTICATED;
    }

    public function idleSeconds(): int
    {
        return $this->idleSeconds;
    }

    public function absoluteSeconds(): int
    {
        return $this->absoluteSeconds;
    }

    /**
     * @return string|null The new ID, or null when the old session no longer exists.
     */
    private function regenerate(string $sessionId, ?string $newState): ?string
    {
        $session = $this->load($sessionId);

        if ($session === null) {
            return null;
        }

        // The absolute deadline is preserved: regenerating must not extend a session's maximum life.
        $absoluteExpiresAt = (int) ($session['absolute_expires_at'] ?? $this->now() + $this->absoluteSeconds);

        $newSessionId = $this->store->regenerate($sessionId);

        if ($newState !== null) {
            $session['state'] = $newState;
        }

        $this->store->write($newSessionId, $session, $this->now() + $this->idleSeconds, $absoluteExpiresAt);

        return $newSessionId;
    }

    private function newSessionId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function now(): int
    {
        return is_callable($this->clock) ? (int) ($this->clock)() : time();
    }
}
