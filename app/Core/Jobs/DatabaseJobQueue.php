<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Jobs;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;

/**
 * The database job queue: enqueue, claim, complete, fail.
 *
 * **Claiming is one atomic statement.** `UPDATE ... ORDER BY ... LIMIT` with a
 * `reserved_at IS NULL` predicate takes row locks, so two runners that execute it at the same
 * moment update disjoint rows. A `SELECT` followed by an `UPDATE` would have the classic race
 * where both runners read the same job, and `SKIP LOCKED` is not in the shared SQL subset this
 * project commits to.
 *
 * **Backoff is exponential and capped.** A failing job is retried after 2^attempts seconds, up
 * to a ceiling, so a broken dependency does not become a busy loop. Once the job's own
 * `max_attempts` ceiling is reached it is dead-lettered: kept in the table with `failed_at` set
 * so an operator can see it, rather than deleted as though it had succeeded.
 */
final class DatabaseJobQueue implements JobDispatcher
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $queue = 'default',
    ) {
    }

    public function dispatch(Job $job): string
    {
        $id = random_int(1, PHP_INT_MAX);

        $this->connection->execute(
            'INSERT INTO jobs (id, queue, type, priority, payload, dedupe_key, available_at, reserved_at, reserved_token, attempts, max_attempts, failed_at, last_error) '
            . 'VALUES (?, ?, ?, ?, ?, NULL, ?, NULL, NULL, 0, ?, NULL, NULL)',
            [
                $id,
                $this->queue,
                $job->type,
                $job->priority,
                json_encode($job->payload, JSON_THROW_ON_ERROR),
                $this->timestamp(time() + $job->delaySec),
                $job->maxAttempts,
            ]
        );

        return (string) $id;
    }

    /**
     * Claim up to `$limit` eligible jobs for one runner.
     *
     * `$token` identifies the claim, so the rows can be read back and a crash leaves a visibly
     * reserved job rather than a silently lost one.
     *
     * @return list<array<string, mixed>>
     */
    public function claim(int $limit, string $token): array
    {
        if ($limit < 1) {
            return [];
        }

        // The LIMIT cannot be a bound parameter; it is an int by signature, never caller text.
        // The claim marker is a dedicated column: a token is not a timestamp, and writing one
        // into reserved_at is what a DATETIME column rejects under strict mode.
        $this->connection->execute(
            'UPDATE jobs SET reserved_at = ?, reserved_token = ? '
            . 'WHERE reserved_token IS NULL AND failed_at IS NULL AND available_at <= ? '
            . 'ORDER BY priority DESC, available_at ASC LIMIT ' . $limit,
            [$this->now(), $token, $this->now()]
        );

        return $this->connection->fetchAll(
            'SELECT * FROM jobs WHERE reserved_token = ? ORDER BY priority DESC, available_at ASC',
            [$token]
        );
    }

    public function complete(int $id): void
    {
        $this->connection->execute('DELETE FROM jobs WHERE id = ?', [$id]);
    }

    /**
     * Record a failed attempt: back off, or dead-letter at the job's ceiling.
     *
     * @return bool Whether the job was dead-lettered.
     */
    public function fail(int $id, int $attempts, int $maxAttempts, string $error): bool
    {
        $next = $attempts + 1;
        $message = mb_substr($error, 0, 500);

        if ($next >= $maxAttempts) {
            $this->connection->execute(
                'UPDATE jobs SET attempts = ?, failed_at = ?, last_error = ?, reserved_at = NULL, reserved_token = NULL WHERE id = ?',
                [$next, $this->now(), $message, $id]
            );

            return true;
        }

        $this->connection->execute(
            'UPDATE jobs SET attempts = ?, available_at = ?, last_error = ?, reserved_at = NULL, reserved_token = NULL WHERE id = ?',
            [$next, $this->timestamp(time() + $this->backoffSeconds($next)), $message, $id]
        );

        return false;
    }

    /**
     * 2, 4, 8 … seconds, capped at five minutes.
     */
    public function backoffSeconds(int $attempts): int
    {
        return min(300, 2 ** max(1, $attempts));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->connection->fetchOne('SELECT * FROM jobs WHERE id = ?', [$id]);
    }

    public function count(): int
    {
        $row = $this->connection->fetchOne('SELECT COUNT(*) AS total FROM jobs');

        return is_array($row) ? (int) ($row['total'] ?? 0) : 0;
    }

    private function now(): string
    {
        return $this->timestamp(time());
    }

    private function timestamp(int $unix): string
    {
        return gmdate('Y-m-d H:i:s', $unix);
    }
}
