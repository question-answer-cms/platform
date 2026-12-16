<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Immutable descriptor for one generated gzipped child sitemap shard (SEO-005).
 */
final readonly class SitemapShard
{
    public function __construct(
        public string $sourceName,
        public string $locale,
        public int $shardNumber,
        public string $path,
        public string $absoluteUrl,
        public string $filePath,
        public int $urlCount,
        public int $uncompressedBytes,
        public int $compressedBytes,
        public string $lastModified,
    ) {
    }
}
