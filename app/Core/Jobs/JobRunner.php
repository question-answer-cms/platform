<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Jobs;

use QuestionAnswer\Contracts\Jobs\Job;
use RuntimeException;
use Throwable;

/**
 * Executes one bounded batch of queued jobs.
 *
 * Two bounds, checked before every job rather than after it: a job count and a wall-clock box.
 * On shared hosting the box is what keeps a batch from outliving the request — exceeding it is
 * a normal outcome, reported as `deferred`, not a failure.
 *
 * Failure classification is deliberate:
 *
 * - **`RuntimeException` is retryable**, per the `JobHandler` contract, so the job backs off.
 * - **`UnknownJobType` is not**, and is dead-lettered immediately: retrying cannot register a
 *   handler that does not exist.
 * - **Any other `Throwable` is treated as fatal** and dead-lettered, because a job that throws
 *   a `TypeError` will throw it again forever.
 */
final class JobRunner
{
    public function __construct(
        private readonly DatabaseJobQueue $queue,
        private readonly JobRegistry $registry,
        private readonly int $batchLimit = 10,
        private readonly int $timeBudgetMs = 500,
    ) {
    }

    public function run(?int $limit = null, ?int $timeBudgetMs = null): JobRunReport
    {
        $limit = $limit ?? $this->batchLimit;
        $budgetMs = $timeBudgetMs ?? $this->timeBudgetMs;
        $deadline = microtime(true) + ($budgetMs / 1000);

        // One token per run: rows claimed by this run are exactly the rows carrying it.
        $token = 'runner-' . bin2hex(random_bytes(8));

        $processed = 0;
        $failed = 0;
        $deadLettered = 0;
        $deferred = false;

        while ($processed + $failed + $deadLettered < $limit) {
            if (microtime(true) >= $deadline) {
                $deferred = true;

                break;
            }

            $rows = $this->queue->claim(1, $token);

            if ($rows === []) {
                break;
            }

            $row = $rows[0];
            $id = (int) ($row['id'] ?? 0);
            $attempts = (int) ($row['attempts'] ?? 0);
            $maxAttempts = (int) ($row['max_attempts'] ?? 5);

            $job = new Job(
                type: (string) ($row['type'] ?? ''),
                payload: $this->decodePayload($row['payload'] ?? null),
                priority: (int) ($row['priority'] ?? Job::PRIORITY_NORMAL),
                maxAttempts: max(1, $maxAttempts),
            );

            try {
                $this->registry->run($job);
                $this->queue->complete($id);
                $processed++;
            } catch (UnknownJobType $unknown) {
                $this->queue->fail($id, $attempts, $attempts + 1, $unknown->getMessage());
                $deadLettered++;
            } catch (RuntimeException $retryable) {
                if ($this->queue->fail($id, $attempts, $maxAttempts, $retryable->getMessage())) {
                    $deadLettered++;
                } else {
                    $failed++;
                }
            } catch (Throwable $fatal) {
                $this->queue->fail($id, $attempts, $attempts + 1, $fatal->getMessage());
                $deadLettered++;
            }
        }

        return new JobRunReport($processed, $failed, $deadLettered, $deferred);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        if (!is_string($payload)) {
            return [];
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
