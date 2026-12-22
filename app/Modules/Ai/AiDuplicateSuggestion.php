<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Strictly advisory duplicate-question suggestion for human moderators (AI-005).
 */
final readonly class AiDuplicateSuggestion
{
    public bool $advisoryOnly;

    public function __construct(
        public string $sourceQuestionId,
        public string $duplicateOfQuestionId,
        public float $confidence,
        public string $rationale,
        public string $providerId,
        public string $model,
        public int $suggestedAt,
    ) {
        if (trim($this->sourceQuestionId) === '' || trim($this->duplicateOfQuestionId) === '') {
            throw new InvalidArgumentException('Duplicate suggestion requires non-empty question IDs.');
        }

        if ($this->sourceQuestionId === $this->duplicateOfQuestionId) {
            throw new InvalidArgumentException('A question cannot be suggested as a duplicate of itself.');
        }

        if ($this->confidence < 0.0 || $this->confidence > 1.0) {
            throw new InvalidArgumentException('Confidence must be between 0.0 and 1.0.');
        }

        $this->advisoryOnly = true;
    }
}
