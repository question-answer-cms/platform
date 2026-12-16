<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Web;

/**
 * Immutable `<link rel="alternate" hreflang="..." href="...">` entry.
 */
final readonly class HreflangLink
{
    public function __construct(
        public string $hreflang,
        public string $href,
    ) {
    }
}
