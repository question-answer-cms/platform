<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Immutable opaque-cursor page response envelope (API-003).
 */
final readonly class CursorPage
{
    /**
     * @param list<array<string, mixed>> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public bool $hasMore,
        public int $limit,
    ) {
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{limit: int, has_more: bool, next_cursor: ?string}}
     */
    public function toArray(): array
    {
        return [
            'data' => $this->items,
            'meta' => [
                'limit' => $this->limit,
                'has_more' => $this->hasMore,
                'next_cursor' => $this->nextCursor,
            ],
        ];
    }
}
