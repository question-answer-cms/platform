<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Verified citation referencing an existing, public content item on this site (AI-004).
 */
final readonly class AiCitation
{
    public function __construct(
        public string $contentId,
        public string $title,
        public string $canonicalPath,
    ) {
        if (trim($this->contentId) === '' || trim($this->title) === '') {
            throw new InvalidArgumentException('Citation requires a non-empty contentId and title.');
        }

        if ($this->canonicalPath === '' || $this->canonicalPath[0] !== '/' || str_starts_with($this->canonicalPath, '//')) {
            throw new InvalidArgumentException(sprintf('Citation canonicalPath "%s" must be a root-relative path on this site.', $this->canonicalPath));
        }
    }
}
