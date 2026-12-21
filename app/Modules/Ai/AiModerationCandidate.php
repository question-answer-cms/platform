<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable search candidate item considered by the optional duplicate and topic-gap
 * detection job (AI-005).
 */
final readonly class AiModerationCandidate
{
    public function __construct(
        public string $questionId,
        public string $title,
        public string $excerpt,
        public string $topicSlug,
        public string $locale,
        public bool $isPublic,
        public bool $hasAcceptedAnswer = false,
        public float $searchScore = 0.0,
    ) {
        if (trim($this->questionId) === '' || trim($this->title) === '') {
            throw new InvalidArgumentException('Moderation candidate requires non-empty questionId and title.');
        }

        if ($this->searchScore < 0.0 || $this->searchScore > 1.0) {
            throw new InvalidArgumentException('searchScore must be between 0.0 and 1.0.');
        }
    }
}
