<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable syndication entry shared by Atom 1.0 and JSON Feed 1.1 (SEO-006, ADR 0002 D5).
 */
final readonly class FeedEntry
{
    public function __construct(
        public string $id,
        public string $title,
        public string $htmlUrl,
        public string $markdownUrl,
        public string $updatedAt,
        public string $publishedAt,
        public string $authorName,
        public string $contentHtml,
        public Visibility $visibility,
        public ?string $summary = null,
        public ?string $authorUrl = null,
        public ?string $locale = null,
    ) {
    }
}
