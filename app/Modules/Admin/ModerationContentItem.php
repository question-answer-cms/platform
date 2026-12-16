<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable projection of a moderatable content item (ADMIN-002).
 */
final readonly class ModerationContentItem
{
    public function __construct(
        public string $id,
        public string $type,
        public string $title,
        public string $body,
        public string $authorId,
        public Visibility $visibility,
        public string $locale,
        public int $updatedAt,
    ) {
    }
}
