<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Read-only search source supplying candidate questions for duplicate and topic-gap
 * analysis (AI-005).
 */
interface AiDuplicateAndGapSearchSource
{
    /**
     * Find similar questions for a source question in the given locale.
     *
     * @return list<AiModerationCandidate>
     */
    public function findSimilarQuestions(string $questionId, string $locale, int $limit): array;

    /**
     * Find unanswered questions under a topic slug in the given locale.
     *
     * @return list<AiModerationCandidate>
     */
    public function findUnansweredByTopic(string $topicSlug, string $locale, int $limit): array;
}
