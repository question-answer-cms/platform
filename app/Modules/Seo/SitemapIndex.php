<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Immutable generated sitemap index artifact and its typed gzip child shards (SEO-005).
 */
final readonly class SitemapIndex
{
    /**
     * @param list<SitemapShard> $shards
     */
    public function __construct(
        public string $xml,
        public array $shards,
        public ?string $lastModified,
    ) {
    }
}
