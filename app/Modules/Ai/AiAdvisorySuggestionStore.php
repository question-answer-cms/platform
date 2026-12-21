<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Append-only advisory suggestion store for moderators (AI-005).
 *
 * Intentionally exposes no content-mutation operations: suggestions are strictly advisory.
 */
interface AiAdvisorySuggestionStore
{
    public function saveDuplicateSuggestion(AiDuplicateSuggestion $suggestion): void;

    public function saveTopicGapSuggestion(AiTopicGapSuggestion $suggestion): void;

    /**
     * @return list<AiDuplicateSuggestion>
     */
    public function listDuplicateSuggestions(): array;

    /**
     * @return list<AiTopicGapSuggestion>
     */
    public function listTopicGapSuggestions(): array;
}
