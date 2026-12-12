<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * One node as the domain sees it: identity, place in thread, lifecycle.
 *
 * `rootId` is carried rather than derived: every read of a thread filters on it, and recomputing it
 * by walking parents on every query would turn a listing into a recursive walk.
 */
final readonly class ContentNode
{
    public function __construct(
        public string $id,
        public ContentNodeType $type,
        public ?string $parentId,
        public string $rootId,
        public int $depth,
        public string $authorId,
        public string $status,
        public string $visibility,
        public string $locale,
        public string $bodyText = '',
    ) {
    }
}
