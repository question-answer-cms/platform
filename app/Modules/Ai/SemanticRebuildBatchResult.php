<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Immutable summary of one bounded batch of `SemanticIndexRebuildJob` (AI-006).
 */
final readonly class SemanticRebuildBatchResult
{
    public function __construct(
        public bool $skipped,
        public int $processedCount = 0,
        public int $skippedHiddenCount = 0,
        public int $remainingCount = 0,
        public bool $hasMore = false,
    ) {
    }
}
