<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use QuestionAnswer\Contracts\Auth\Actor;

/**
 * Deterministic PHP relevance scorer mirroring SearchService::searchFiltered() (SEARCH-002 / SEARCH-003).
 *
 * Uses the exact same visibility gate, query normalisation, term extraction (length >= 3, up to 8
 * unique terms), row-local weighting (title occurrences x3 + body occurrences x1), and total order
 * (relevance DESC, id ASC). This lets CI verify the fixed relevance benchmark suite deterministically
 * on every pull request alongside the MySQL/MariaDB integration tests.
 */
final class SearchRelevanceScorer
{
    public const TITLE_WEIGHT = 3;

    public const BODY_WEIGHT = 1;

    /**
     * Rank a set of candidate documents for the given actor and query.
     *
     * @param list<array{id: string, type: string, title: string|null, bodyText: string, authorId: string, status: string, visibility: string, deletedAt?: string|null}> $documents
     *
     * @return list<array{id: string, relevance: int}>
     *
     * @throws SearchRejected When the query exceeds SearchService::MAX_QUERY_LENGTH.
     */
    public function rank(Actor $actor, string $query, array $documents): array
    {
        $normalised = $this->normalise($query);

        if ($normalised === '') {
            return [];
        }

        $terms = $this->terms($normalised);

        if ($terms === []) {
            return [];
        }

        $actorId = $actor->userId ?? '';
        $scored = [];

        foreach ($documents as $doc) {
            if (!in_array($doc['type'], ['question', 'answer'], true)) {
                continue;
            }

            if (($doc['deletedAt'] ?? null) !== null) {
                continue;
            }

            $isPublic = $doc['status'] === 'published' && $doc['visibility'] === 'public';
            $isOwner = $actorId !== '' && $doc['authorId'] === $actorId;

            if (!$isPublic && !$isOwner) {
                continue;
            }

            $title = mb_strtolower($doc['title'] ?? '');
            $body = mb_strtolower($doc['bodyText']);
            $score = 0;

            foreach ($terms as $term) {
                $score += self::TITLE_WEIGHT * substr_count($title, $term);
                $score += self::BODY_WEIGHT * substr_count($body, $term);
            }

            if ($score > 0) {
                $scored[] = ['id' => $doc['id'], 'relevance' => $score];
            }
        }

        usort(
            $scored,
            static function (array $left, array $right): int {
                $byScore = $right['relevance'] <=> $left['relevance'];

                return $byScore !== 0 ? $byScore : strcmp($left['id'], $right['id']);
            }
        );

        return $scored;
    }

    /**
     * @throws SearchRejected
     */
    private function normalise(string $query): string
    {
        $query = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $query) ?? $query;
        $query = preg_replace('/\s+/', ' ', $query) ?? $query;
        $query = trim($query);

        if (mb_strlen($query) > SearchService::MAX_QUERY_LENGTH) {
            throw SearchRejected::because(
                'the query must be at most ' . SearchService::MAX_QUERY_LENGTH . ' characters'
            );
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    private function terms(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [];
        }

        $terms = [];

        foreach ($parts as $part) {
            if (mb_strlen($part) >= 3) {
                $terms[] = $part;
            }
        }

        return array_slice(array_values(array_unique($terms)), 0, 8);
    }
}
