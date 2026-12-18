<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable result of running one bounded batch of update migrations (UPD-005).
 */
final readonly class MigrationBatchResult
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ROLLED_BACK = 'rolled_back';

    /**
     * @param list<string> $appliedInBatch Migration versions applied during this request batch.
     * @param list<string> $allApplied     All migration versions applied so far for this update.
     * @param list<string> $pending        Remaining migration versions not yet applied.
     */
    public function __construct(
        public string $status,
        public array $appliedInBatch,
        public array $allApplied,
        public array $pending,
        public bool $backupRestored,
        public ?string $failedVersion,
        public string $report,
    ) {
    }
}
