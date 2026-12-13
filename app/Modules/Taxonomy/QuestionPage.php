<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Taxonomy;

/**
 * A page of question ids from a topic, with the cursor for the next page.
 *
 * Keyset rather than offset: an offset page repeats or skips rows when questions are added between
 * requests, and a topic listing is exactly the page people scroll while content changes.
 */
final readonly class QuestionPage
{
    /**
     * @param list<string> $questionIds
     */
    public function __construct(
        public array $questionIds,
        public ?string $nextCursor,
    ) {
    }
}
