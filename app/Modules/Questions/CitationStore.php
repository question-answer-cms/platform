<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * Persistence for citations and the canonical answer.
 */
interface CitationStore
{
    /**
     * Add a citation, returning its id. A repeated URL on the same node is refused by the unique key.
     */
    public function add(string $nodeId, Citation $citation): string;

    /**
     * @return list<Citation>
     */
    public function forNode(string $nodeId): array;

    /**
     * An editor checked the link. Returns false when the citation does not exist.
     */
    public function markVerified(string $citationId): bool;

    public function setCanonicalAnswer(string $questionId, ?string $answerId): void;

    public function canonicalAnswer(string $questionId): ?string;

    public function answerBelongsTo(string $answerId, string $questionId): bool;
}
