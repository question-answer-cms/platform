<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Database-backed storage contract for semantic retrieval embeddings (AI-006).
 */
interface AiEmbeddingStore
{
    public function upsert(AiEmbeddingVector $vector): void;

    public function deleteByContentId(string $contentId): void;

    /**
     * @return list<AiEmbeddingVector>
     */
    public function findByLocale(string $locale, int $limit = 1000): array;

    public function countByLocale(string $locale): int;
}
