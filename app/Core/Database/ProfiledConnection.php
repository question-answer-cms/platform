<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use Closure;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\QueryProfiler;
use Throwable;

/**
 * Records the shape, duration and count of each query, and can be switched off entirely.
 *
 * Three deliberate properties:
 *
 * - **Off means off.** When disabled, the decorator forwards the call and does no timing,
 *   no shaping and no allocation, so production pays a boolean rather than a stopwatch. The
 *   default is off: profiling is a diagnostic, and a diagnostic that is always on is a cost
 *   nobody measures.
 * - **A profiler failure never breaks a request.** The recording call is wrapped, so a
 *   broken profiler degrades to no profiling rather than to a failed page. Losing a metric is
 *   acceptable; losing the query is not.
 * - **Only the shape is recorded.** Statements pass through `SqlShape`, so inline literals
 *   are replaced before anything is stored, and `lastInsertId()` — which carries no SQL — is
 *   not recorded at all.
 */
final class ProfiledConnection implements Connection
{
    public function __construct(
        private readonly Connection $inner,
        private readonly QueryProfiler $profiler,
        private readonly bool $enabled = false,
    ) {
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->measure($sql, fn (): array => $this->inner->fetchAll($sql, $params));
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->measure($sql, fn (): ?array => $this->inner->fetchOne($sql, $params));
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->measure($sql, fn (): int => $this->inner->execute($sql, $params));
    }

    public function lastInsertId(): string
    {
        // Not a statement: recording it would inflate the query count with a call that the
        // budget is not meant to cover.
        return $this->inner->lastInsertId();
    }

    /**
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    private function measure(string $sql, Closure $operation): mixed
    {
        if (!$this->enabled) {
            return $operation();
        }

        $startedAt = microtime(true);

        try {
            return $operation();
        } finally {
            $durationMs = (microtime(true) - $startedAt) * 1000.0;

            try {
                $this->profiler->record(SqlShape::normalize($sql), $durationMs);
            } catch (Throwable) {
                // A broken profiler must not fail the request it is observing.
            }
        }
    }
}
