<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable embedding vector persisted in the application relational database (AI-006).
 *
 * Requires no external vector service: vectors are stored as JSON float arrays in SQL
 * and compared via L2-normalized cosine similarity.
 */
final readonly class AiEmbeddingVector
{
    /**
     * @param list<float> $values
     */
    public function __construct(
        public string $contentId,
        public string $locale,
        public string $model,
        public array $values,
        public string $contentHash,
        public int $updatedAt,
    ) {
        if (trim($this->contentId) === '' || trim($this->locale) === '' || trim($this->model) === '') {
            throw new InvalidArgumentException('Embedding vector requires non-empty contentId, locale, and model.');
        }

        if ($this->values === []) {
            throw new InvalidArgumentException('Embedding vector values must not be empty.');
        }

        if ($this->updatedAt <= 0) {
            throw new InvalidArgumentException('Embedding updatedAt must be a positive UNIX timestamp.');
        }
    }

    /**
     * Compute cosine similarity between two equal-dimension vectors in [-1.0, 1.0].
     */
    public function cosineSimilarity(self $other): float
    {
        $dim = count($this->values);
        if ($dim !== count($other->values)) {
            throw new InvalidArgumentException('Cannot compute cosine similarity across mismatched vector dimensions.');
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        for ($i = 0; $i < $dim; $i++) {
            $a = $this->values[$i];
            $b = $other->values[$i];
            $dot += $a * $b;
            $normA += $a * $a;
            $normB += $b * $b;
        }

        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
