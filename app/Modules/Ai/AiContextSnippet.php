<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable retrieved site content snippet passed to an AI model as quoted untrusted data (AI-003).
 */
final readonly class AiContextSnippet
{
    public function __construct(
        public string $id,
        public string $title,
        public string $body,
        public string $locale = 'en',
        public bool $isPublic = true,
    ) {
        if (trim($this->id) === '' || trim($this->title) === '') {
            throw new InvalidArgumentException('Context snippet requires a non-empty id and title.');
        }
    }
}
