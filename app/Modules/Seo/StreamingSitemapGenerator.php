<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Seo\SitemapSource;
use RuntimeException;
use XMLWriter;

/**
 * Generates a sitemaps.org sitemap index and streamed gzipped child sitemaps (SEO-005, ADR 0002 D4).
 *
 * Guarantees:
 * - Strictly honours the sitemaps.org protocol limits: at most 50,000 URLs and 50 MB
 *   (52,428,800 bytes) uncompressed per child file, and at most 50,000 sitemaps per index.
 * - Streams entries through `XMLWriter` directly into `gzwrite()` in bounded chunks so
 *   memory stays O(1) even across 100,000+ documents.
 * - Anchors every `<lastmod>` to the content revision timestamp, never generation time,
 *   and omits `<changefreq>` and `<priority>`.
 * - Rejects cross-host URLs, non-http(s) URLs, and control characters fail-closed.
 */
final class StreamingSitemapGenerator
{
    public const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    public const MAX_URLS_PER_SHARD = 50000;

    public const MAX_UNCOMPRESSED_BYTES = 52428800;

    public const MAX_SITEMAPS_PER_INDEX = 50000;

    private const CLOSING_TAG = "</urlset>\n";

    private readonly string $baseUrl;

    private readonly string $outputDir;

    /**
     * @throws InvalidArgumentException When configuration bounds or base URL are invalid.
     */
    public function __construct(
        string $baseUrl,
        string $outputDir,
        private readonly string $defaultLocale = 'en',
        private readonly int $maxUrlsPerShard = self::MAX_URLS_PER_SHARD,
        private readonly int $maxUncompressedBytes = self::MAX_UNCOMPRESSED_BYTES,
        private readonly int $pageSize = 1000,
        private readonly int $maxSitemapsPerIndex = self::MAX_SITEMAPS_PER_INDEX,
    ) {
        $normalizedBase = rtrim(trim($baseUrl), '/');

        if (
            $normalizedBase === ''
            || preg_match('/[\x00-\x1f\x7f]/', $normalizedBase) === 1
            || preg_match('#^https?://[^\s/]+(?:/[^\s]*)?$#i', $normalizedBase) !== 1
        ) {
            throw new InvalidArgumentException(sprintf('Base URL must be a valid http(s) origin, got "%s".', $baseUrl));
        }

        if ($this->maxUrlsPerShard < 1 || $this->maxUrlsPerShard > self::MAX_URLS_PER_SHARD) {
            throw new InvalidArgumentException('maxUrlsPerShard must be between 1 and 50000.');
        }

        if ($this->maxUncompressedBytes < 256 || $this->maxUncompressedBytes > self::MAX_UNCOMPRESSED_BYTES) {
            throw new InvalidArgumentException('maxUncompressedBytes must be between 256 and 52428800.');
        }

        if ($this->pageSize < 1) {
            throw new InvalidArgumentException('pageSize must be at least 1.');
        }

        if ($this->maxSitemapsPerIndex < 1 || $this->maxSitemapsPerIndex > self::MAX_SITEMAPS_PER_INDEX) {
            throw new InvalidArgumentException('maxSitemapsPerIndex must be between 1 and 50000.');
        }

        $this->baseUrl = $normalizedBase;
        $this->outputDir = rtrim($outputDir, '/' . chr(92));
    }

    /**
     * Stream all sources across all locales into typed gzip child sitemaps and build the index.
     *
     * @param list<SitemapSource> $sources
     * @param list<string>        $locales Validated installed locale tags.
     */
    public function generate(array $sources, array $locales): SitemapIndex
    {
        if (!is_dir($this->outputDir) && !mkdir($this->outputDir, 0750, true) && !is_dir($this->outputDir)) {
            throw new RuntimeException(sprintf('Unable to create sitemap directory "%s".', $this->outputDir));
        }

        $allShards = [];
        $newestIndexLastMod = null;

        foreach ($sources as $source) {
            $sourceName = $source->name();

            if (preg_match('/^[a-z][a-z0-9-]{0,63}$/', $sourceName) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid sitemap source name "%s".', $sourceName));
            }

            foreach ($locales as $locale) {
                $shards = $this->streamSourceLocale($source, $sourceName, $locale);

                foreach ($shards as $shard) {
                    if (count($allShards) >= $this->maxSitemapsPerIndex) {
                        throw new RuntimeException(sprintf(
                            'Sitemap index exceeds the protocol limit of %d sitemaps.',
                            $this->maxSitemapsPerIndex
                        ));
                    }

                    $allShards[] = $shard;

                    if ($newestIndexLastMod === null || strcmp($shard->lastModified, $newestIndexLastMod) > 0) {
                        $newestIndexLastMod = $shard->lastModified;
                    }
                }
            }
        }

        $xml = $this->renderIndexXml($allShards);

        return new SitemapIndex(
            xml: $xml,
            shards: $allShards,
            lastModified: $newestIndexLastMod,
        );
    }

    public function indexResponse(SitemapIndex $index): Response
    {
        $headers = [
            'Content-Type' => 'application/xml; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=3600',
        ];

        return new Response(200, $index->xml, $headers);
    }

    public function shardResponse(SitemapShard $shard): Response
    {
        $bytes = file_get_contents($shard->filePath);

        if ($bytes === false) {
            throw new RuntimeException(sprintf('Unable to read sitemap shard "%s".', $shard->filePath));
        }

        return new Response(
            status: 200,
            body: $bytes,
            headers: [
                'Content-Type' => 'application/gzip',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'public, max-age=3600',
            ],
        );
    }

    /**
     * @return list<SitemapShard>
     */
    private function streamSourceLocale(SitemapSource $source, string $sourceName, string $locale): array
    {
        $shards = [];
        $shardNumber = 0;
        $cursor = null;

        /** @var array{gz: resource, writer: XMLWriter, filePath: string, relPath: string, shardNumber: int, urlCount: int, uncompressedBytes: int, lastMod: string}|null $state */
        $state = null;

        $closingTagBytes = strlen(self::CLOSING_TAG);
        $entryWriter = new XMLWriter();
        $entryWriter->openMemory();

        while (true) {
            $fetchedInPage = 0;
            $lastLoc = null;

            foreach ($source->entries($locale, $cursor, $this->pageSize) as $entry) {
                $fetchedInPage++;
                $loc = $this->validateLoc($entry['loc']);
                $lastmod = $this->validateLastMod($entry['lastmod']);
                $lastLoc = $loc;

                $entryXml = $this->renderSingleUrlXml($entryWriter, $loc, $lastmod);
                $entryBytes = strlen($entryXml);

                if ($state === null) {
                    $shardNumber++;
                    $state = $this->openShard($sourceName, $locale, $shardNumber);
                } elseif (
                    $state['urlCount'] >= $this->maxUrlsPerShard
                    || ($state['uncompressedBytes'] + $entryBytes + $closingTagBytes) > $this->maxUncompressedBytes
                ) {
                    $shards[] = $this->closeShard($sourceName, $locale, $state);
                    $shardNumber++;
                    $state = $this->openShard($sourceName, $locale, $shardNumber);
                }

                if (($state['uncompressedBytes'] + $entryBytes + $closingTagBytes) > $this->maxUncompressedBytes) {
                    gzclose($state['gz']);
                    throw new RuntimeException('Single sitemap entry exceeds the configured byte limit.');
                }

                if (gzwrite($state['gz'], $entryXml) === false) {
                    gzclose($state['gz']);
                    throw new RuntimeException('Failed writing sitemap entry to gzip stream.');
                }

                $state['uncompressedBytes'] += $entryBytes;
                $state['urlCount']++;

                if ($state['lastMod'] === '' || strcmp($lastmod, $state['lastMod']) > 0) {
                    $state['lastMod'] = $lastmod;
                }
            }

            if ($fetchedInPage === 0 || $fetchedInPage < $this->pageSize || $lastLoc === null || $lastLoc === $cursor) {
                break;
            }

            $cursor = $lastLoc;
        }

        if ($state !== null) {
            $shards[] = $this->closeShard($sourceName, $locale, $state);
        }

        return $shards;
    }

    /**
     * @return array{gz: resource, writer: XMLWriter, filePath: string, relPath: string, shardNumber: int, urlCount: int, uncompressedBytes: int, lastMod: string}
     */
    private function openShard(string $sourceName, string $locale, int $shardNumber): array
    {
        $fileName = $this->shardFileName($sourceName, $locale, $shardNumber);
        $relPath = '/sitemaps/' . $fileName;
        $filePath = $this->outputDir . DIRECTORY_SEPARATOR . $fileName;

        $handle = gzopen($filePath, 'wb6');

        if ($handle === false) {
            throw new RuntimeException(sprintf('Unable to open gzip sitemap "%s" for writing.', $filePath));
        }

        $xmlWriter = new XMLWriter();
        $xmlWriter->openMemory();
        $xmlWriter->startDocument('1.0', 'UTF-8');
        $xmlWriter->startElement('urlset');
        $xmlWriter->writeAttribute('xmlns', self::SITEMAP_NS);
        $xmlWriter->text("\n");

        $headerChunk = $xmlWriter->flush(true);

        if (!is_string($headerChunk)) {
            gzclose($handle);
            throw new RuntimeException('XMLWriter failed to flush sitemap header.');
        }

        if (gzwrite($handle, $headerChunk) === false) {
            gzclose($handle);
            throw new RuntimeException('Failed writing sitemap header to gzip stream.');
        }

        return [
            'gz' => $handle,
            'writer' => $xmlWriter,
            'filePath' => $filePath,
            'relPath' => $relPath,
            'shardNumber' => $shardNumber,
            'urlCount' => 0,
            'uncompressedBytes' => strlen($headerChunk),
            'lastMod' => '',
        ];
    }

    /**
     * @param array{gz: resource, writer: XMLWriter, filePath: string, relPath: string, shardNumber: int, urlCount: int, uncompressedBytes: int, lastMod: string} $state
     */
    private function closeShard(string $sourceName, string $locale, array $state): SitemapShard
    {
        $state['writer']->endElement();
        $state['writer']->endDocument();
        $tailChunk = $state['writer']->flush(true);

        if (!is_string($tailChunk)) {
            gzclose($state['gz']);
            throw new RuntimeException('XMLWriter failed to flush sitemap footer.');
        }

        $written = gzwrite($state['gz'], $tailChunk);
        gzclose($state['gz']);

        if ($written === false) {
            throw new RuntimeException('Failed writing sitemap footer to gzip stream.');
        }

        $uncompressedBytes = $state['uncompressedBytes'] + strlen($tailChunk);
        $compressedSize = filesize($state['filePath']);

        if ($compressedSize === false) {
            throw new RuntimeException(sprintf('Unable to stat gzip sitemap "%s".', $state['filePath']));
        }

        return new SitemapShard(
            sourceName: $sourceName,
            locale: $locale,
            shardNumber: $state['shardNumber'],
            path: $state['relPath'],
            absoluteUrl: $this->baseUrl . $state['relPath'],
            filePath: $state['filePath'],
            urlCount: $state['urlCount'],
            uncompressedBytes: $uncompressedBytes,
            compressedBytes: $compressedSize,
            lastModified: $state['lastMod'],
        );
    }

    private function renderSingleUrlXml(XMLWriter $writer, string $loc, string $lastmod): string
    {
        $writer->startElement('url');
        $writer->writeElement('loc', $loc);
        $writer->writeElement('lastmod', $lastmod);
        $writer->endElement();

        return $writer->outputMemory(true) . "\n";
    }

    /**
     * @param list<SitemapShard> $shards
     */
    private function renderIndexXml(array $shards): string
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('sitemapindex');
        $writer->writeAttribute('xmlns', self::SITEMAP_NS);

        foreach ($shards as $shard) {
            $writer->startElement('sitemap');
            $writer->writeElement('loc', $shard->absoluteUrl);

            if ($shard->lastModified !== '') {
                $writer->writeElement('lastmod', $shard->lastModified);
            }

            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory(true);
    }

    private function shardFileName(string $sourceName, string $locale, int $shardNumber): string
    {
        if (strtolower($locale) === strtolower($this->defaultLocale)) {
            return sprintf('%s-%d.xml.gz', $sourceName, $shardNumber);
        }

        $safeLocale = preg_replace('/[^a-zA-Z0-9-]/', '', $locale) ?? $locale;

        return sprintf('%s-%s-%d.xml.gz', $sourceName, strtolower($safeLocale), $shardNumber);
    }

    private function validateLoc(string $loc): string
    {
        if ($loc === '' || preg_match('/[\x00-\x1f\x7f\s]/', $loc) === 1) {
            throw new InvalidArgumentException('Sitemap URL contains invalid characters.');
        }

        if (!str_starts_with($loc, $this->baseUrl . '/') && $loc !== $this->baseUrl) {
            throw new InvalidArgumentException(sprintf(
                'Sitemap URL "%s" does not belong to the configured single host "%s".',
                $loc,
                $this->baseUrl
            ));
        }

        return $loc;
    }

    private function validateLastMod(string $lastmod): string
    {
        if (
            $lastmod === ''
            || preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2}))?$/', $lastmod) !== 1
        ) {
            throw new InvalidArgumentException(sprintf(
                'Sitemap lastmod must be a valid RFC 3339 date/timestamp, got "%s".',
                $lastmod
            ));
        }

        return $lastmod;
    }
}
