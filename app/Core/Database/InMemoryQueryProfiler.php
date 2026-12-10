<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use QuestionAnswer\Contracts\Database\QueryProfiler;

/**
 * Per-request profiler held in memory.
 *
 * One instance per request: the counters are reset by the request boundary, not shared
 * between requests, so a count of eight means eight queries for *this* page rather than for
 * the process lifetime.
 */
final class InMemoryQueryProfiler implements QueryProfiler
{
    /**
     * @var list<array{sql: string, durationMs: float}>
     */
    private array $entries = [];

    private float $totalDurationMs = 0.0;

    public function record(string $sql, float $durationMs): void
    {
        $this->entries[] = ['sql' => $sql, 'durationMs' => $durationMs];
        $this->totalDurationMs += $durationMs;
    }

    public function queryCount(): int
    {
        return count($this->entries);
    }

    public function totalDurationMs(): float
    {
        return $this->totalDurationMs;
    }

    public function entries(): array
    {
        return $this->entries;
    }

    public function reset(): void
    {
        $this->entries = [];
        $this->totalDurationMs = 0.0;
    }
}
