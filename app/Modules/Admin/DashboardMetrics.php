<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable snapshot of the Admin dashboard metrics (ADMIN-001).
 */
final readonly class DashboardMetrics
{
    public const QUEUE_HEALTHY = 'healthy';
    public const QUEUE_DEGRADED = 'degraded';
    public const QUEUE_CRITICAL = 'critical';

    public function __construct(
        public int $publishedQuestions,
        public int $publishedAnswers,
        public int $draftNodes,
        public int $pendingModeration,
        public int $pendingJobs,
        public int $failedJobs,
        public string $queueHealth,
    ) {
    }
}
