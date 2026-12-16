<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Filter criteria for listing moderatable content (ADMIN-002).
 */
final readonly class ContentFilter
{
    public int $limit;

    public function __construct(
        public ?string $type = null,
        public ?Visibility $visibility = null,
        public ?string $authorId = null,
        public ?string $locale = null,
        public ?string $query = null,
        int $limit = 50,
    ) {
        $this->limit = max(1, min(200, $limit));
    }
}
