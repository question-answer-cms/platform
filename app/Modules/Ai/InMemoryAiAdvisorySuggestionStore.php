<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * In-memory `AiAdvisorySuggestionStore` for unit tests and lightweight moderation queues (AI-005).
 */
final class InMemoryAiAdvisorySuggestionStore implements AiAdvisorySuggestionStore
{
    /**
     * @var list<AiDuplicateSuggestion>
     */
    private array $duplicates = [];

    /**
     * @var list<AiTopicGapSuggestion>
     */
    private array $gaps = [];

    public function saveDuplicateSuggestion(AiDuplicateSuggestion $suggestion): void
    {
        $this->duplicates[] = $suggestion;
    }

    public function saveTopicGapSuggestion(AiTopicGapSuggestion $suggestion): void
    {
        $this->gaps[] = $suggestion;
    }

    public function listDuplicateSuggestions(): array
    {
        return $this->duplicates;
    }

    public function listTopicGapSuggestions(): array
    {
        return $this->gaps;
    }
}
