<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

/**
 * One page of search results and the cursor for the next one.
 */
final readonly class SearchPage
{
    /**
     * @param list<array{id: string, type: string, title: string|null, snippet: string, relevance: float, score: int, answerCount: int, authorId: string, locale: string, visibility: string, status: string, createdAt: string}> $results
     */
    public function __construct(
        public array $results,
        public ?string $nextCursor,
        public bool $hasMore,
    ) {
    }
}
