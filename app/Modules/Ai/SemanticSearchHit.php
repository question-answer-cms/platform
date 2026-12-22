<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Immutable ranked search hit returned by `OptionalSemanticRetriever` (AI-006).
 */
final readonly class SemanticSearchHit
{
    public function __construct(
        public string $contentId,
        public float $score,
    ) {
    }
}
