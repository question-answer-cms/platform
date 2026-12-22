<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Provider-independent text-to-embedding contract for optional semantic retrieval (AI-006).
 */
interface AiEmbeddingProvider
{
    public function isEnabled(): bool;

    public function modelId(): string;

    /**
     * Generate a non-empty float embedding vector for the given text.
     *
     * @return list<float>
     */
    public function embed(string $text): array;
}
