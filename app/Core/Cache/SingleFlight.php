<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Cache\StampedeLock;
use Throwable;

/**
 * Single-flight recomputation around a cache entry: one caller computes, the rest do not pile on.
 *
 * Three outcomes, in order of preference:
 *
 * 1. **Fresh** — return it, compute nothing.
 * 2. **Stale and somebody is recomputing** — return the stale value immediately. A slightly old
 *    page is a better answer than a thundering herd, and this is the case the stale window exists
 *    for.
 * 3. **Cold and somebody is recomputing** — wait a short, bounded time for their result, then
 *    compute anyway. Failing the request because another process is busy would turn cache
 *    contention into an outage; computing a second time is merely wasteful.
 *
 * The lock is released in a `finally`, so an exception in the compute callable cannot leave the
 * cache wedged. A crashed process is covered by the lock's own expiry.
 */
final class SingleFlight
{
    /**
     * @param int $pollMs    How long to sleep between checks while waiting.
     * @param int $maxWaitMs Upper bound on how long a cold waiter blocks.
     */
    public function __construct(
        private readonly AtomicFileCache $cache,
        private readonly StampedeLock $lock,
        private readonly int $pollMs = 25,
        private readonly int $maxWaitMs = 400,
    ) {
    }

    /**
     * @param callable(): mixed $compute
     * @param list<string>      $tags
     *
     * @return mixed
     */
    public function remember(
        string $key,
        int $ttlSeconds,
        callable $compute,
        array $tags = [],
        int $staleSeconds = 0,
    ): mixed {
        $exists = $this->cache->has($key);

        if ($exists && !$this->cache->isStale($key)) {
            return $this->cache->get($key);
        }

        // A lock TTL comfortably above the wait bound: nobody should hold it longer than a waiter
        // is prepared to wait, and if they do, the waiter has already moved on.
        $token = $this->lock->acquire($key, max(2, (int) ceil($this->maxWaitMs / 1000) + 2));

        if ($token === null) {
            if ($exists && $this->cache->has($key)) {
                // Stale, and somebody is already recomputing: serve what we have. Passing the
                // compute callable as get()'s default would evaluate it eagerly and defeat the
                // whole point, which is what a test caught here.
                return $this->cache->get($key);
            }

            $this->waitForFresh($key);

            $fresh = $this->cache->get($key);

            return $fresh ?? $this->computeAndStore($key, $ttlSeconds, $compute, $tags, $staleSeconds);
        }

        try {
            return $this->computeAndStore($key, $ttlSeconds, $compute, $tags, $staleSeconds);
        } finally {
            $this->lock->release($key, $token);
        }
    }

    /**
     * @param callable(): mixed $compute
     * @param list<string>      $tags
     */
    private function computeAndStore(string $key, int $ttlSeconds, callable $compute, array $tags, int $staleSeconds): mixed
    {
        $value = $compute();
        $this->cache->setWithTags($key, $value, $ttlSeconds, $tags, $staleSeconds);

        return $value;
    }

    private function waitForFresh(string $key): void
    {
        $deadline = microtime(true) + ($this->maxWaitMs / 1000);

        while (microtime(true) < $deadline) {
            usleep(max(1, $this->pollMs) * 1000);

            if ($this->cache->has($key) && !$this->cache->isStale($key)) {
                return;
            }
        }
    }

    /**
     * Exposed for tests: whether the current callable would compute, without running it.
     */
    public function wouldCompute(string $key): bool
    {
        return !$this->cache->has($key) || $this->cache->isStale($key);
    }
}
