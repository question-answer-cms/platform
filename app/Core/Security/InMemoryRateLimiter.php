<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\RateLimiter;

/**
 * An in-memory limiter with the same window semantics as the database one.
 *
 * It exists for tests and for a single-request scope, not as a production substitute: a per-process
 * counter enforces nothing across PHP-FPM workers, and saying so is the point of the name.
 */
final class InMemoryRateLimiter implements RateLimiter
{
    /**
     * @var array<string, array{windowStart: int, attempts: int}>
     */
    private array $windows = [];

    /**
     * @param callable(): int|null $clock
     */
    public function __construct(
        private mixed $clock = null,
    ) {
    }

    public function hit(string $key, int $maxAttempts, int $windowSeconds): array
    {
        if ($maxAttempts < 1 || $windowSeconds < 1) {
            return ['allowed' => false, 'remaining' => 0, 'retryAfterSeconds' => max(1, $windowSeconds)];
        }

        $now = $this->now();
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;

        $current = $this->windows[$key] ?? null;

        if ($current === null || $current['windowStart'] < $windowStart) {
            $current = ['windowStart' => $windowStart, 'attempts' => 0];
        }

        $current['attempts']++;
        $this->windows[$key] = $current;

        $allowed = $current['attempts'] <= $maxAttempts;

        return [
            'allowed' => $allowed,
            'remaining' => max(0, $maxAttempts - $current['attempts']),
            'retryAfterSeconds' => $allowed ? 0 : max(1, ($windowStart + $windowSeconds) - $now),
        ];
    }

    public function reset(string $key): void
    {
        unset($this->windows[$key]);
    }

    public function attemptsFor(string $key): int
    {
        return $this->windows[$key]['attempts'] ?? 0;
    }

    private function now(): int
    {
        return is_callable($this->clock) ? (int) ($this->clock)() : time();
    }
}
