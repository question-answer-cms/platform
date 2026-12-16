<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Single curated link entry in `/llms.txt` (SEO-007, llms.txt v2 format).
 */
final readonly class LlmsTxtEntry
{
    public function __construct(
        public string $title,
        public string $url,
        public ?string $description = null,
    ) {
    }
}
