<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Database\Connection;
use RuntimeException;

/**
 * Aggregates bounded Admin dashboard metrics: content counts, queue health, and pending moderation.
 */
final class AdminDashboardService
{
    public const DEGRADED_PENDING_THRESHOLD = 50;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?Authorizer $authorizer = null,
    ) {
    }

    /**
     * @throws RuntimeException When the actor is not authorized to view the admin dashboard.
     */
    public function metrics(Actor $actor): DashboardMetrics
    {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || array_intersect($actor->roles, ['admin', 'editor']) === []
        ) {
            throw new RuntimeException('Only authenticated administrators and editors may view the admin dashboard.');
        }

        $this->authorizer?->authorize($actor, 'admin.dashboard.view', 'admin');

        $contentRow = $this->connection->fetchOne(
            "SELECT "
            . "SUM(CASE WHEN type = 'question' AND status = 'published' AND deleted_at IS NULL THEN 1 ELSE 0 END) AS published_questions, "
            . "SUM(CASE WHEN type = 'answer' AND status = 'published' AND deleted_at IS NULL THEN 1 ELSE 0 END) AS published_answers, "
            . "SUM(CASE WHEN status = 'draft' AND deleted_at IS NULL THEN 1 ELSE 0 END) AS draft_nodes, "
            . "SUM(CASE WHEN status = 'moderated' AND deleted_at IS NULL THEN 1 ELSE 0 END) AS pending_moderation "
            . 'FROM content_nodes'
        );

        $queueRow = $this->connection->fetchOne(
            "SELECT "
            . "SUM(CASE WHEN status IN ('pending', 'reserved') THEN 1 ELSE 0 END) AS pending_jobs, "
            . "SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_jobs "
            . 'FROM jobs'
        );

        $publishedQuestions = $this->toInt($contentRow['published_questions'] ?? 0);
        $publishedAnswers = $this->toInt($contentRow['published_answers'] ?? 0);
        $draftNodes = $this->toInt($contentRow['draft_nodes'] ?? 0);
        $pendingModeration = $this->toInt($contentRow['pending_moderation'] ?? 0);
        $pendingJobs = $this->toInt($queueRow['pending_jobs'] ?? 0);
        $failedJobs = $this->toInt($queueRow['failed_jobs'] ?? 0);

        $queueHealth = match (true) {
            $failedJobs > 0 => DashboardMetrics::QUEUE_CRITICAL,
            $pendingJobs >= self::DEGRADED_PENDING_THRESHOLD => DashboardMetrics::QUEUE_DEGRADED,
            default => DashboardMetrics::QUEUE_HEALTHY,
        };

        return new DashboardMetrics(
            publishedQuestions: $publishedQuestions,
            publishedAnswers: $publishedAnswers,
            draftNodes: $draftNodes,
            pendingModeration: $pendingModeration,
            pendingJobs: $pendingJobs,
            failedJobs: $failedJobs,
            queueHealth: $queueHealth,
        );
    }

    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
