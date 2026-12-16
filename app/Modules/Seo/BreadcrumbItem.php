<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Immutable breadcrumb item matching a visible breadcrumb link (SEO-003).
 */
final readonly class BreadcrumbItem
{
    public function __construct(
        public string $name,
        public string $url,
    ) {
    }
}
