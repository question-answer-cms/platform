<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Immutable result of grounding an AI draft with verified citations, removed-citation
 * flags, and model provenance (AI-004).
 */
final readonly class GroundedDraftResult
{
    /**
     * @param list<AiCitation>          $verifiedCitations
     * @param list<RemovedCitationFlag> $removedCitations
     */
    public function __construct(
        public AiDraft $draft,
        public AiProvenance $provenance,
        public array $verifiedCitations,
        public array $removedCitations,
    ) {
    }

    public function hasRemovedCitations(): bool
    {
        return $this->removedCitations !== [];
    }
}
