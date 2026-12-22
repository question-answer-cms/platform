<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable document passed to the bounded semantic index rebuild job (AI-006).
 */
final readonly class SemanticIndexDocument
{
    public function __construct(
        public string $contentId,
        public string $locale,
        public string $title,
        public string $bodyText,
        public bool $isPublic,
    ) {
        if (trim($this->contentId) === '' || trim($this->locale) === '') {
            throw new InvalidArgumentException('Semantic index document requires non-empty contentId and locale.');
        }
    }

    public function indexableText(): string
    {
        return trim($this->title . "\n" . $this->bodyText);
    }
}
