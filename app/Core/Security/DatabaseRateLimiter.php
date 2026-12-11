<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Security\RateLimiter;

/**
 * A database-backed fixed-window limiter whose incrementation is one statement.
 *
 * **The atomicity is the upsert, not the read.** A read-then-write limiter loses updates under
 * concurrency exactly when it matters — a burst of parallel login attempts — so `hit()` issues a
 * single `INSERT ... ON DUPLICATE KEY UPDATE` that increments the counter or rolls it into a new
 * window, and only then reads the value back. A concurrent caller can therefore make the value we
 * read *higher* than our own contribution, which fails closed; it cannot make it lower.
 *
 * **The window is fixed, not sliding.** A fixed window lets at most `2 × max` requests through
 * across a boundary, which is acceptable for brute-force defence and costs one row per key. A
 * sliding log would need a row per attempt and a delete on every hit; that is `CACHE`'s sort of
 * problem, not this one.
 *
 * The table is `rate_limits` (see `CreateRateLimits`). Keys are hashed before storage so a key can
 * be an email address or an IP without widening the column or leaking it in a query plan.
 */
final class DatabaseRateLimiter implements RateLimiter
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function hit(string $key, int $maxAttempts, int $windowSeconds): array
    {
        if ($maxAttempts < 1) {
            return ['allowed' => false, 'remaining' => 0, 'retryAfterSeconds' => $windowSeconds];
        }

        if ($windowSeconds < 1) {
            // A zero window means "no window", which cannot enforce anything; refuse rather than
            // allow every request.
            return ['allowed' => false, 'remaining' => 0, 'retryAfterSeconds' => 1];
        }

        $now = time();
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;
        $hashed = hash('sha256', $key);
        $timestamp = gmdate('Y-m-d H:i:s');

        // One statement: start a new window when the stored one is older, otherwise increment.
        $this->connection->execute(
            'INSERT INTO rate_limits (limiter_key, window_start, attempts, updated_at) '
            . 'VALUES (?, ?, 1, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'attempts = IF(window_start < VALUES(window_start), 1, attempts + 1), '
            . 'window_start = IF(window_start < VALUES(window_start), VALUES(window_start), window_start), '
            . 'updated_at = VALUES(updated_at)',
            [$hashed, $windowStart, $timestamp]
        );

        $row = $this->connection->fetchOne(
            'SELECT attempts, window_start FROM rate_limits WHERE limiter_key = ?',
            [$hashed]
        );

        $attempts = (int) ($row['attempts'] ?? $maxAttempts + 1);
        $started = (int) ($row['window_start'] ?? $windowStart);

        $allowed = $attempts <= $maxAttempts;
        $retryAfter = $allowed ? 0 : max(1, ($started + $windowSeconds) - $now);

        return [
            'allowed' => $allowed,
            'remaining' => max(0, $maxAttempts - $attempts),
            'retryAfterSeconds' => $retryAfter,
        ];
    }

    public function reset(string $key): void
    {
        $this->connection->execute(
            'DELETE FROM rate_limits WHERE limiter_key = ?',
            [hash('sha256', $key)]
        );
    }
}
