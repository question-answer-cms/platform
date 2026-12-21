<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Strictly advisory unanswered topic-gap suggestion for human moderators (AI-005).
 */
final readonly class AiTopicGapSuggestion
{
    public bool $advisoryOnly;

    /**
     * @param list<string> $unansweredQuestionIds
     */
    public function __construct(
        public string $topicSlug,
        public string $locale,
        public string $summary,
        public array $unansweredQuestionIds,
        public string $providerId,
        public string $model,
        public int $suggestedAt,
    ) {
        if (trim($this->topicSlug) === '' || trim($this->summary) === '') {
            throw new InvalidArgumentException('Topic gap suggestion requires non-empty topicSlug and summary.');
        }

        if ($this->unansweredQuestionIds === []) {
            throw new InvalidArgumentException('Topic gap suggestion must reference at least one public unanswered question.');
        }

        $this->advisoryOnly = true;
    }
}
