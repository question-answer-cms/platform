<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use DOMDocument;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Seo\SitemapSource;
use QuestionAnswer\Modules\Seo\PublicDocumentSitemapSource;
use QuestionAnswer\Modules\Seo\StreamingSitemapGenerator;

/**
 * Verifies SEO-005 (ADR 0002 D4): sitemap index listing typed gzip children within the
 * 50,000 URL and 50 MB limits, lastmod anchored to content revision, streaming XMLWriter
 * generation with bounded memory on a 100,000-document fixture, and strict exclusion of
 * draft/private/moderated/deleted URLs (SEC-D-04).
 */
final class SitemapIndexAndStreamedShardsTest extends TestCase
{
    private const BASE_URL = 'https://qa.example.com';

    private string $outputDir = '';

    protected function setUp(): void
    {
        $this->outputDir = sys_get_temp_dir() . '/qa-seo-005-' . bin2hex(random_bytes(8));
        mkdir($this->outputDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->outputDir)) {
            return;
        }

        $files = scandir($this->outputDir);

        if ($files !== false) {
            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                $full = $this->outputDir . DIRECTORY_SEPARATOR . $file;

                if (is_file($full)) {
                    unlink($full);
                }
            }
        }

        rmdir($this->outputDir);
    }

    public function testIndexListsTypedGzipChildrenWithRevisionLastmodAndNoChangefreqOrPriority(): void
    {
        $questions = new PublicDocumentSitemapSource(
            name: 'questions',
            pageFetcher: static function (string $locale, ?string $cursor, int $limit): iterable {
                $rows = $locale === 'en'
                    ? [
                        [
                            'loc' => 'https://qa.example.com/questions/alpha',
                            'lastmod' => '2026-11-10T08:00:00Z',
                            'visibility' => Visibility::PUBLIC,
                        ],
                        [
                            'loc' => 'https://qa.example.com/questions/beta&gamma',
                            'lastmod' => '2026-11-15T12:30:00Z',
                            'visibility' => Visibility::PUBLIC,
                        ],
                    ]
                    : [
                        [
                            'loc' => 'https://qa.example.com/de/questions/alpha',
                            'lastmod' => '2026-11-12T09:15:00Z',
                            'visibility' => Visibility::PUBLIC,
                        ],
                    ];

                $emitted = 0;

                foreach ($rows as $row) {
                    if ($cursor !== null && strcmp($row['loc'], $cursor) <= 0) {
                        continue;
                    }

                    yield $row;
                    $emitted++;

                    if ($emitted >= $limit) {
                        break;
                    }
                }
            },
            lastModifiedResolver: static fn (string $locale): ?string => $locale === 'en'
                ? '2026-11-15T12:30:00Z'
                : '2026-11-12T09:15:00Z',
        );

        $topics = new PublicDocumentSitemapSource(
            name: 'topics',
            pageFetcher: static function (string $locale, ?string $cursor, int $limit): iterable {
                if ($locale !== 'en' || $cursor !== null) {
                    return;
                }

                yield [
                    'loc' => 'https://qa.example.com/topics/caching',
                    'lastmod' => '2026-11-01T00:00:00Z',
                    'visibility' => Visibility::PUBLIC,
                ];
            },
            lastModifiedResolver: static fn (string $locale): ?string => $locale === 'en' ? '2026-11-01T00:00:00Z' : null,
        );

        $generator = new StreamingSitemapGenerator(self::BASE_URL, $this->outputDir, defaultLocale: 'en');
        $index = $generator->generate([$questions, $topics], ['en', 'de']);

        self::assertCount(3, $index->shards);
        self::assertSame('/sitemaps/questions-1.xml.gz', $index->shards[0]->path);
        self::assertSame('2026-11-15T12:30:00Z', $index->shards[0]->lastModified);
        self::assertSame('/sitemaps/questions-de-1.xml.gz', $index->shards[1]->path);
        self::assertSame('2026-11-12T09:15:00Z', $index->shards[1]->lastModified);
        self::assertSame('/sitemaps/topics-1.xml.gz', $index->shards[2]->path);
        self::assertSame('2026-11-15T12:30:00Z', $index->lastModified);

        // Validate index XML parses cleanly and omits changefreq/priority.
        $indexDom = new DOMDocument();
        self::assertTrue($indexDom->loadXML($index->xml));
        self::assertSame('sitemapindex', $indexDom->documentElement?->localName);
        self::assertSame(3, $indexDom->getElementsByTagName('sitemap')->length);
        self::assertStringContainsString('https://qa.example.com/sitemaps/questions-1.xml.gz', $index->xml);
        self::assertStringContainsString('<lastmod>2026-11-15T12:30:00Z</lastmod>', $index->xml);

        // Validate gzipped child XML parses cleanly, escapes & properly, and omits changefreq/priority.
        $childResponse = $generator->shardResponse($index->shards[0]);
        self::assertSame(200, $childResponse->status);
        self::assertSame('application/gzip', $childResponse->headers['Content-Type']);
        self::assertSame('nosniff', $childResponse->headers['X-Content-Type-Options']);

        $xml = gzdecode($childResponse->body);
        self::assertIsString($xml);
        self::assertStringNotContainsString('<changefreq>', $xml);
        self::assertStringNotContainsString('<priority>', $xml);
        self::assertStringContainsString('beta&amp;gamma', $xml);

        $childDom = new DOMDocument();
        self::assertTrue($childDom->loadXML($xml));
        self::assertSame('urlset', $childDom->documentElement?->localName);
        self::assertSame(2, $childDom->getElementsByTagName('url')->length);

        $indexResponse = $generator->indexResponse($index);
        self::assertSame(200, $indexResponse->status);
        self::assertSame('application/xml; charset=utf-8', $indexResponse->headers['Content-Type']);
    }

    public function testPrivateDraftModeratedAndDeletedUrlsNeverAppearInSitemap(): void
    {
        $source = new PublicDocumentSitemapSource(
            name: 'questions',
            pageFetcher: static function (string $locale, ?string $cursor, int $limit): iterable {
                if ($cursor !== null) {
                    return;
                }

                yield [
                    'loc' => 'https://qa.example.com/questions/public-1',
                    'lastmod' => '2026-12-01T10:00:00Z',
                    'visibility' => Visibility::PUBLIC,
                ];
                yield [
                    'loc' => 'https://qa.example.com/questions/secret-draft',
                    'lastmod' => '2026-12-02T10:00:00Z',
                    'visibility' => Visibility::DRAFT,
                ];
                yield [
                    'loc' => 'https://qa.example.com/questions/secret-private',
                    'lastmod' => '2026-12-03T10:00:00Z',
                    'visibility' => Visibility::PRIVATE,
                ];
                yield [
                    'loc' => 'https://qa.example.com/questions/secret-moderated',
                    'lastmod' => '2026-12-04T10:00:00Z',
                    'visibility' => Visibility::MODERATED,
                ];
                yield [
                    'loc' => 'https://qa.example.com/questions/secret-deleted',
                    'lastmod' => '2026-12-05T10:00:00Z',
                    'visibility' => Visibility::DELETED,
                ];
            },
            lastModifiedResolver: static fn (string $locale): ?string => '2026-12-01T10:00:00Z',
        );

        $generator = new StreamingSitemapGenerator(self::BASE_URL, $this->outputDir);
        $index = $generator->generate([$source], ['en']);

        self::assertCount(1, $index->shards);
        self::assertSame(1, $index->shards[0]->urlCount);
        self::assertSame('2026-12-01T10:00:00Z', $index->shards[0]->lastModified);

        $raw = file_get_contents($index->shards[0]->filePath);
        self::assertIsString($raw);
        $xml = gzdecode($raw);
        self::assertIsString($xml);

        self::assertStringContainsString('https://qa.example.com/questions/public-1', $xml);
        self::assertStringNotContainsString('secret-draft', $xml);
        self::assertStringNotContainsString('secret-private', $xml);
        self::assertStringNotContainsString('secret-moderated', $xml);
        self::assertStringNotContainsString('secret-deleted', $xml);
    }

    public function testUncompressedByteLimitSplitsChildShardsCleanly(): void
    {
        $source = new PublicDocumentSitemapSource(
            name: 'questions',
            pageFetcher: static function (string $locale, ?string $cursor, int $limit): iterable {
                $start = 1;

                if ($cursor !== null) {
                    $pos = strrpos($cursor, '-');

                    if ($pos !== false) {
                        $start = ((int) substr($cursor, $pos + 1)) + 1;
                    }
                }

                for ($i = $start; $i <= 10 && ($i - $start) < $limit; $i++) {
                    yield [
                        'loc' => sprintf('https://qa.example.com/questions/item-%02d', $i),
                        'lastmod' => '2026-12-01T00:00:00Z',
                        'visibility' => Visibility::PUBLIC,
                    ];
                }
            },
            lastModifiedResolver: static fn (string $locale): ?string => '2026-12-01T00:00:00Z',
        );

        $byteCap = 600;
        $generator = new StreamingSitemapGenerator(
            baseUrl: self::BASE_URL,
            outputDir: $this->outputDir,
            maxUrlsPerShard: 50000,
            maxUncompressedBytes: $byteCap,
            pageSize: 5,
        );

        $index = $generator->generate([$source], ['en']);

        self::assertGreaterThan(1, count($index->shards));

        $totalUrls = 0;

        foreach ($index->shards as $shard) {
            $raw = file_get_contents($shard->filePath);
            self::assertIsString($raw);
            $xml = gzdecode($raw);
            self::assertIsString($xml);

            self::assertLessThanOrEqual($byteCap, strlen($xml));
            self::assertLessThanOrEqual($byteCap, $shard->uncompressedBytes);

            $dom = new DOMDocument();
            self::assertTrue($dom->loadXML($xml));
            $totalUrls += $dom->getElementsByTagName('url')->length;
        }

        self::assertSame(10, $totalUrls);
    }

    public function testStreamsHundredThousandDocumentFixtureWithBoundedMemoryAndProtocolLimits(): void
    {
        $totalDocs = 100000;

        $source = new class ($totalDocs) implements SitemapSource {
            public function __construct(private readonly int $total)
            {
            }

            public function name(): string
            {
                return 'questions';
            }

            public function entries(string $locale, ?string $cursor, int $limit): iterable
            {
                $start = 1;

                if ($cursor !== null) {
                    $pos = strrpos($cursor, '/q-');

                    if ($pos !== false) {
                        $start = ((int) substr($cursor, $pos + 3)) + 1;
                    }
                }

                $end = min($this->total, $start + $limit - 1);

                for ($i = $start; $i <= $end; $i++) {
                    yield [
                        'loc' => sprintf('https://qa.example.com/questions/q-%06d', $i),
                        'lastmod' => $i === $this->total ? '2026-12-16T03:00:00Z' : '2026-12-01T00:00:00Z',
                    ];
                }
            }

            public function lastModified(string $locale): ?string
            {
                return '2026-12-16T03:00:00Z';
            }
        };

        $generator = new StreamingSitemapGenerator(
            baseUrl: self::BASE_URL,
            outputDir: $this->outputDir,
            pageSize: 2000,
        );

        gc_collect_cycles();
        $memBefore = memory_get_usage(false);

        $index = $generator->generate([$source], ['en']);

        $memAfter = memory_get_usage(false);
        $memoryDeltaBytes = max(0, $memAfter - $memBefore);

        // 100,000 URLs split into exactly 2 shards of 50,000 each.
        self::assertCount(2, $index->shards);
        self::assertSame('/sitemaps/questions-1.xml.gz', $index->shards[0]->path);
        self::assertSame(50000, $index->shards[0]->urlCount);
        self::assertSame('2026-12-01T00:00:00Z', $index->shards[0]->lastModified);
        self::assertLessThanOrEqual(StreamingSitemapGenerator::MAX_UNCOMPRESSED_BYTES, $index->shards[0]->uncompressedBytes);

        self::assertSame('/sitemaps/questions-2.xml.gz', $index->shards[1]->path);
        self::assertSame(50000, $index->shards[1]->urlCount);
        self::assertSame('2026-12-16T03:00:00Z', $index->shards[1]->lastModified);
        self::assertLessThanOrEqual(StreamingSitemapGenerator::MAX_UNCOMPRESSED_BYTES, $index->shards[1]->uncompressedBytes);

        // Streaming XMLWriter + gzwrite keeps retained heap growth well under 16 MB for 100k docs.
        self::assertLessThan(
            16 * 1024 * 1024,
            $memoryDeltaBytes,
            sprintf('Retained memory grew by %d bytes across 100k documents.', $memoryDeltaBytes)
        );
    }

    public function testRejectsCrossHostUrlFailClosed(): void
    {
        $source = new class () implements SitemapSource {
            public function name(): string
            {
                return 'questions';
            }

            public function entries(string $locale, ?string $cursor, int $limit): iterable
            {
                yield [
                    'loc' => 'https://evil.example/questions/injected',
                    'lastmod' => '2026-12-01T00:00:00Z',
                ];
            }

            public function lastModified(string $locale): ?string
            {
                return '2026-12-01T00:00:00Z';
            }
        };

        $generator = new StreamingSitemapGenerator(self::BASE_URL, $this->outputDir);

        $this->expectException(InvalidArgumentException::class);
        $generator->generate([$source], ['en']);
    }
}
