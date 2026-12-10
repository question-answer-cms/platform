<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Jobs;

use Closure;

/**
 * Runs a small batch after the response has been flushed, when the SAPI allows it.
 *
 * The point of `fastcgi_finish_request()` (FPM) or `litespeed_finish_request()` (LiteSpeed) is
 * that the visitor already has their bytes, so the work does not cost them latency. When
 * neither exists — mod_php, the CLI, most minimal hosts — the runner does **nothing**: the work
 * is deferred to the next request or the cron entry. Running it inline would put the work on the
 * visitor's latency, which is the opposite of the goal.
 *
 * The batch is a callable rather than a concrete `JobRunner`, so a test can prove the ordering
 * (flush, then work) without a database or an FPM process.
 */
final class OpportunisticRunner
{
    /**
     * @param Closure(int|null, int|null): JobRunReport $runBatch
     * @param Closure(): void|null                     $flush
     */
    public function __construct(
        private readonly Closure $runBatch,
        private readonly ?Closure $flush = null,
    ) {
    }

    public static function forRunner(JobRunner $runner, ?Closure $flush = null): self
    {
        return new self(
            static fn (?int $limit = null, ?int $budgetMs = null): JobRunReport => $runner->run($limit, $budgetMs),
            $flush,
        );
    }

    /**
     * @return JobRunReport|null Null when finish-request is unavailable, meaning "deferred".
     */
    public function afterResponse(?int $limit = null, ?int $timeBudgetMs = null): ?JobRunReport
    {
        $flush = $this->flush ?? self::detectFlush();

        if ($flush === null) {
            return null;
        }

        $flush();

        return ($this->runBatch)($limit, $timeBudgetMs);
    }

    /**
     * A callable that hands the response to the client, or null when the SAPI cannot.
     */
    private static function detectFlush(): ?Closure
    {
        if (function_exists('fastcgi_finish_request')) {
            /** @var Closure(): void $flush */
            $flush = static function (): void {
                fastcgi_finish_request();
            };

            return $flush;
        }

        if (function_exists('litespeed_finish_request')) {
            /** @var Closure(): void $flush */
            $flush = static function (): void {
                litespeed_finish_request();
            };

            return $flush;
        }

        return null;
    }
}
