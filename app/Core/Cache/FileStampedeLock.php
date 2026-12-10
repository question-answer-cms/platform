<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Cache\StampedeLock;

/**
 * Single-flight locking on the filesystem, by exclusive create.
 *
 * `fopen($path, 'x')` is the primitive: the operating system creates the file only if it does not
 * already exist, atomically. That is a test-and-set with no lock server and no `flock` held across
 * the work, which matters on shared hosting where the recomputation may take longer than a
 * request.
 *
 * **A crashed holder must not wedge the cache**, so a lock file carries its expiry and an expired
 * one is stolen. The steal is deliberately best-effort: two waiters can both decide the lock is
 * dead, and the second `fopen('x')` after the unlink fails — that loser returns null and serves
 * stale data, which is exactly what it would have done anyway.
 *
 * The TTL carries jitter for the same reason cache entries do: a cohort of waiters that all decide
 * to steal at the same moment should not all succeed in turn.
 */
final class FileStampedeLock implements StampedeLock
{
    public function __construct(
        private readonly string $directory,
        private readonly float $jitterRatio = 0.2,
    ) {
    }

    /**
     * @phpstan-impure Creating a lock file is a side effect; without this, analysis assumes the
     * second attempt after a steal cannot differ from the first.
     */
    public function acquire(string $key, int $ttlSeconds = 10): ?string
    {
        if ($ttlSeconds < 1) {
            return null;
        }

        $path = $this->path($key);
        $this->ensureDirectory();

        $token = bin2hex(random_bytes(12));
        $payload = (string) json_encode([
            'token' => $token,
            'expires' => time() + $ttlSeconds + $this->jitter($ttlSeconds),
        ], JSON_THROW_ON_ERROR);

        if ($this->createExclusively($path, $payload)) {
            return $token;
        }

        $existing = $this->read($path);

        if ($existing !== null && $existing['expires'] >= time()) {
            return null;
        }

        // Expired or unreadable: steal it. Losing the race is a normal outcome.
        @unlink($path);

        return $this->createExclusively($path, $payload) ? $token : null;
    }

    /**
     * @phpstan-impure
     */
    public function release(string $key, string $token): void
    {
        $existing = $this->read($this->path($key));

        if ($existing === null || !hash_equals($existing['token'], $token)) {
            return;
        }

        @unlink($this->path($key));
    }

    /**
     * @return array{token: string, expires: int}|null
     */
    /**
     * @phpstan-impure
     *
     * @return array{token: string, expires: int}|null
     */
    public function current(string $key): ?array
    {
        $existing = $this->read($this->path($key));

        return $existing !== null && $existing['expires'] >= time() ? $existing : null;
    }

    /**
     * @phpstan-impure
     */
    private function createExclusively(string $path, string $payload): bool
    {
        $handle = @fopen($path, 'x');

        if ($handle === false) {
            return false;
        }

        fwrite($handle, $payload);
        fclose($handle);

        return true;
    }

    /**
     * @return array{token: string, expires: int}|null
     */
    private function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if (!is_string($contents)) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($contents, true, 4);

        if (!is_array($decoded) || !is_string($decoded['token'] ?? null) || !is_int($decoded['expires'] ?? null)) {
            // A half-written or corrupt lock is treated as no lock: the alternative is a cache
            // that never recomputes because a stale file cannot be read or trusted.
            return null;
        }

        return ['token' => $decoded['token'], 'expires' => $decoded['expires']];
    }

    private function jitter(int $ttlSeconds): int
    {
        if ($this->jitterRatio <= 0.0) {
            return 0;
        }

        return random_int(0, (int) ceil($ttlSeconds * $this->jitterRatio));
    }

    private function path(string $key): string
    {
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.lock';
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
    }
}
