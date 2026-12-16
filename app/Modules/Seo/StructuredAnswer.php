<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable visible answer input for JSON-LD QAPage generation (SEO-003).
 */
final readonly class StructuredAnswer
{
    /**
     * @param list<StructuredComment> $comments
     */
    public function __construct(
        public string $id,
        public string $text,
        public string $authorName,
        public string $createdAt,
        public ?string $updatedAt,
        public int $upvoteCount,
        public bool $accepted,
        public Visibility $visibility,
        public ?string $authorUrl = null,
        public array $comments = [],
    ) {
    }
}
