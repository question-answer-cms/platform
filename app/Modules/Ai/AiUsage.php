<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Token usage counters reported by an AI provider response (AI-001).
 */
final readonly class AiUsage
{
    public function __construct(
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $totalTokens = 0,
    ) {
        if ($this->promptTokens < 0 || $this->completionTokens < 0 || $this->totalTokens < 0) {
            throw new InvalidArgumentException('Token counts must be non-negative.');
        }
    }
}
