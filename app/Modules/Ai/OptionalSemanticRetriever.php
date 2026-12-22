<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Optional database-backed semantic retriever (AI-006).
 *
 * Off by default (`enabled = false`): when disabled, `search()` returns an empty list
 * with zero embedding calls and zero database queries.
 */
final class OptionalSemanticRetriever
{
    public const DEFAULT_SCAN_LIMIT = 1000;

    public function __construct(
        private readonly AiEmbeddingProvider $embeddingProvider,
        private readonly AiEmbeddingStore $store,
        private readonly bool $enabled = false,
        private readonly int $scanLimit = self::DEFAULT_SCAN_LIMIT,
    ) {
        if ($this->scanLimit < 1) {
            throw new InvalidArgumentException('scanLimit must be >= 1.');
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->embeddingProvider->isEnabled();
    }

    /**
     * Rank database-stored embeddings by cosine similarity for the given query and locale.
     *
     * @return list<SemanticSearchHit>
     */
    public function search(string $query, string $locale = 'en', int $limit = 10): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        $trimmed = trim($query);
        if ($trimmed === '' || $limit < 1) {
            return [];
        }

        $stored = $this->store->findByLocale($locale, $this->scanLimit);
        if ($stored === []) {
            return [];
        }

        $queryValues = $this->embeddingProvider->embed($trimmed);
        $queryVector = new AiEmbeddingVector(
            contentId: '_query',
            locale: $locale,
            model: $this->embeddingProvider->modelId(),
            values: $queryValues,
            contentHash: hash('sha256', $trimmed),
            updatedAt: 1,
        );

        $hits = [];
        foreach ($stored as $candidate) {
            if (count($candidate->values) !== count($queryVector->values)) {
                continue;
            }

            $score = $queryVector->cosineSimilarity($candidate);
            if ($score > 0.0) {
                $hits[] = new SemanticSearchHit($candidate->contentId, $score);
            }
        }

        usort(
            $hits,
            static function (SemanticSearchHit $a, SemanticSearchHit $b): int {
                $cmp = $b->score <=> $a->score;

                return $cmp !== 0 ? $cmp : strcmp($a->contentId, $b->contentId);
            },
        );

        return array_slice($hits, 0, $limit);
    }

    /**
     * Evaluate semantic retrieval quality against a fixed relevance benchmark (e.g. SEARCH-003).
     *
     * @param list<array{query: string, expectedTopId: string, locale?: string}> $cases
     *
     * @return array{total: int, top1_hits: int, topk_hits: int, top1_accuracy: float, topk_recall: float}
     */
    public function evaluateRelevance(array $cases, int $topK = 3): array
    {
        $total = count($cases);
        if ($total === 0) {
            return [
                'total' => 0,
                'top1_hits' => 0,
                'topk_hits' => 0,
                'top1_accuracy' => 0.0,
                'topk_recall' => 0.0,
            ];
        }

        $top1Hits = 0;
        $topKHits = 0;

        foreach ($cases as $case) {
            $locale = $case['locale'] ?? 'en';
            $results = $this->search($case['query'], $locale, $topK);
            $rankedIds = array_map(static fn (SemanticSearchHit $h): string => $h->contentId, $results);

            if (($rankedIds[0] ?? null) === $case['expectedTopId']) {
                $top1Hits++;
            }

            if (in_array($case['expectedTopId'], $rankedIds, true)) {
                $topKHits++;
            }
        }

        return [
            'total' => $total,
            'top1_hits' => $top1Hits,
            'topk_hits' => $topKHits,
            'top1_accuracy' => (float) $top1Hits / (float) $total,
            'topk_recall' => (float) $topKHits / (float) $total,
        ];
    }
}
