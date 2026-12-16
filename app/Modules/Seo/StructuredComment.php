<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable visible comment/clarification input for JSON-LD generation (SEO-003).
 */
final readonly class StructuredComment
{
    public function __construct(
        public string $id,
        public string $text,
        public string $authorName,
        public string $createdAt,
        public Visibility $visibility,
        public ?string $authorUrl = null,
    ) {
    }
}
