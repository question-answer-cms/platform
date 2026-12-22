<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Immutable summary returned by `DuplicateAndGapDetectionJob::run()` (AI-005).
 */
final readonly class DuplicateAndGapAnalysisResult
{
    /**
     * @param list<AiDuplicateSuggestion> $duplicateSuggestions
     * @param list<AiTopicGapSuggestion>  $topicGapSuggestions
     */
    public function __construct(
        public bool $skipped,
        public array $duplicateSuggestions = [],
        public array $topicGapSuggestions = [],
        public int $filteredHiddenCount = 0,
    ) {
    }
}
