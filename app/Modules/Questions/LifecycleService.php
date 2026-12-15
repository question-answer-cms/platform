<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Archiving and purging content according to the lifecycle settings.
 *
 * **Archiving hides; purging deletes.** Archiving moves published content to `moderated` with an
 * `archived` reason, so it stays readable by moderators and can be restored — that is the difference
 * between something being old and something being gone. Purging sets `deleted_at` and `deleted`
 * status on content that is already moderated or deleted and older than the threshold; the row stays
 * for audit and cascades are the database's job.
 *
 * A zero threshold disables the operation: an installation that wants neither gets neither.
 */
final class LifecycleService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
    ) {
    }

    public function archive(LifecycleSettings $settings, ?int $now = null): int
    {
        if ($settings->archiveAfterDays <= 0) {
            return 0;
        }

        $cutoff = $this->cutoff($settings->archiveAfterDays, $now ?? time());

        return $this->transactions->run(function () use ($cutoff): int {
            return $this->connection->execute(
                "UPDATE content_nodes SET status = 'moderated', moderation_reason = 'archived', updated_at = ? "
                . "WHERE status = 'published' AND updated_at < ? AND deleted_at IS NULL",
                [$this->now(), $cutoff]
            );
        });
    }

    public function purge(LifecycleSettings $settings, ?int $now = null): int
    {
        if ($settings->purgeAfterDays <= 0) {
            return 0;
        }

        $cutoff = $this->cutoff($settings->purgeAfterDays, $now ?? time());

        return $this->transactions->run(function () use ($cutoff): int {
            return $this->connection->execute(
                "UPDATE content_nodes SET status = 'deleted', deleted_at = ? WHERE status IN ('deleted', 'moderated') "
                . 'AND deleted_at IS NULL AND updated_at < ?',
                [$this->now(), $cutoff]
            );
        });
    }

    private function cutoff(int $days, int $now): string
    {
        return gmdate('Y-m-d H:i:s', $now - ($days * 86_400));
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
