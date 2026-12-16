<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable visible question input for JSON-LD QAPage generation (SEO-003).
 */
final readonly class StructuredQuestion
{
    /**
     * @param list<StructuredAnswer>  $answers
     * @param list<StructuredComment> $comments
     * @param list<BreadcrumbItem>    $breadcrumbs
     */
    public function __construct(
        public string $id,
        public string $locale,
        public string $canonicalUrl,
        public string $title,
        public string $bodyText,
        public string $authorName,
        public string $createdAt,
        public ?string $updatedAt,
        public int $upvoteCount,
        public Visibility $visibility,
        public array $answers = [],
        public array $comments = [],
        public array $breadcrumbs = [],
        public ?string $authorUrl = null,
        public ?string $siteUrl = null,
    ) {
    }
}
