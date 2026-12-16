<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

/**
 * Immutable document entry stored inside a single locale partition of PerLocaleSearchIndex (I18N-008).
 */
final readonly class IndexedDocument
{
    public function __construct(
        public string $id,
        public string $type,
        public ?string $title,
        public string $bodyText,
        public string $authorId,
        public string $locale,
        public string $visibility,
        public string $status,
        public string $createdAt,
        public int $score,
        public int $answerCount,
        public ?string $deletedAt,
        public string $normalizedTitle,
        public string $normalizedBody,
    ) {
    }
}
