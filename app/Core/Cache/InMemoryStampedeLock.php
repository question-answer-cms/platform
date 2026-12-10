<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Cache\StampedeLock;

/**
 * The reference stampede lock: first writer wins, everybody else waits for the cache.
 *
 * `acquire()` returns a token or null. The token matters: `release()` only clears the lock if the
 * caller still holds it, so a worker that overran its TTL cannot delete the lock a *second* worker
 * has since acquired. Releasing without the token would let a slow request delete a fast
 * request's lock and let a third request in — the stampede the lock exists to prevent.
 */
final class InMemoryStampedeLock implements StampedeLock
{
    /**
     * @var array<string, array{token: string, expiresAt: int}>
     */
    private array $locks = [];

    public function acquire(string $key, int $ttlSeconds = 10): ?string
    {
        if ($ttlSeconds < 1) {
            return null;
        }

        $now = time();
        $existing = $this->locks[$key] ?? null;

        if ($existing !== null && $existing['expiresAt'] >= $now) {
            return null;
        }

        $token = bin2hex(random_bytes(12));
        $this->locks[$key] = ['token' => $token, 'expiresAt' => $now + $ttlSeconds];

        return $token;
    }

    public function release(string $key, string $token): void
    {
        $existing = $this->locks[$key] ?? null;

        if ($existing === null || $existing['token'] !== $token) {
            return;
        }

        unset($this->locks[$key]);
    }

    public function isLocked(string $key): bool
    {
        $existing = $this->locks[$key] ?? null;

        return $existing !== null && $existing['expiresAt'] >= time();
    }

    public function clear(): void
    {
        $this->locks = [];
    }
}
