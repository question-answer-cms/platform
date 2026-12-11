<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

use QuestionAnswer\Contracts\Database\QueryProfiler;

/**
 * Per-request timings, query totals and memory, collected only when debug is on.
 *
 * The profiler is deliberately passive: it holds numbers, it never writes them anywhere. The
 * toolbar decides what to show and the caller decides whether to construct a profiler at all, so a
 * production request pays nothing for a feature it does not use.
 *
 * Timings are in milliseconds as floats, because the interesting stages are sub-millisecond and
 * rounding them to zero would make the display useless for exactly the regressions it exists to
 * find.
 */
final class RequestProfiler
{
    /**
     * @var array<string, float>
     */
    private array $starts = [];

    /**
     * @var array<string, float>
     */
    private array $timings = [];

    private readonly int|float $startedAt;

    public function __construct(
        private readonly ?QueryProfiler $queries = null,
    ) {
        $this->startedAt = hrtime(true);
    }

    public function start(string $stage): void
    {
        $this->starts[$stage] = hrtime(true);
    }

    public function stop(string $stage): void
    {
        $started = $this->starts[$stage] ?? null;

        if ($started === null) {
            return;
        }

        $this->timings[$stage] = ($this->timings[$stage] ?? 0.0) + $this->elapsedMs($started);
        unset($this->starts[$stage]);
    }

    /**
     * Time a callable as a named stage.
     *
     * @param callable(): mixed $work
     */
    public function stage(string $stage, callable $work): mixed
    {
        $this->start($stage);

        try {
            return $work();
        } finally {
            $this->stop($stage);
        }
    }

    /**
     * @return array<string, float> Stage name to milliseconds, in first-started order.
     */
    public function timings(): array
    {
        $timings = $this->timings;

        foreach (array_keys($this->starts) as $stage) {
            // A stage still running when the toolbar is built is reported to now, not dropped.
            $timings[$stage] = ($timings[$stage] ?? 0.0) + $this->elapsedMs($this->starts[$stage]);
        }

        return $timings;
    }

    public function totalMs(): float
    {
        return $this->elapsedMs($this->startedAt);
    }

    public function memoryUsageBytes(): int
    {
        return memory_get_usage(true);
    }

    public function memoryPeakBytes(): int
    {
        return memory_get_peak_usage(true);
    }

    public function queryCount(): int
    {
        return $this->queries?->queryCount() ?? 0;
    }

    public function queryDurationMs(): float
    {
        return $this->queries?->totalDurationMs() ?? 0.0;
    }

    /**
     * A `Server-Timing` header value: one metric per stage, plus the query total and the request
     * total, so a browser's network panel shows where the time went.
     */
    public function serverTiming(): string
    {
        $metrics = [];

        foreach ($this->timings() as $stage => $milliseconds) {
            $metrics[] = $this->metricName($stage) . ';dur=' . $this->format($milliseconds);
        }

        $metrics[] = 'db;dur=' . $this->format($this->queryDurationMs());
        $metrics[] = 'total;dur=' . $this->format($this->totalMs());

        return implode(', ', $metrics);
    }

    public function reset(): void
    {
        $this->starts = [];
        $this->timings = [];
        $this->queries?->reset();
    }

    /**
     * A metric name must be a valid HTTP token; anything else is replaced rather than quoted away.
     */
    private function metricName(string $stage): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]/', '_', $stage) ?? 'stage';

        return $name === '' ? 'stage' : $name;
    }

    private function format(float $milliseconds): string
    {
        return number_format($milliseconds, 3, '.', '');
    }

    private function elapsedMs(int|float $started): float
    {
        return (hrtime(true) - $started) / 1_000_000;
    }
}
