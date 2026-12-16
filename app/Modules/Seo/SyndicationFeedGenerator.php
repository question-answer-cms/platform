<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use XMLWriter;

/**
 * Generates RFC 4287 Atom 1.0 and JSON Feed 1.1 feeds with discovery headers and
 * HTTP 304 conditional GET support (SEO-006, ADR 0002 D5).
 *
 * Guarantees:
 * - Only `Visibility::PUBLIC` entries enter feeds (SEC-D-04).
 * - Entry count is capped (default 50).
 * - Atom entries carry unique `<id>`, RFC 3339 `<updated>`/`<published>`, `<author>`,
 *   and alternate links to both the HTML page and its Markdown (`.md`) representation.
 * - JSON Feed 1.1 mirrors the exact same entries.
 * - Conditional requests matching `If-None-Match` or `If-Modified-Since` return `304`.
 */
final class SyndicationFeedGenerator
{
    public const ATOM_NS = 'http://www.w3.org/2005/Atom';

    public const JSON_FEED_VERSION = 'https://jsonfeed.org/version/1.1';

    public const DEFAULT_MAX_ENTRIES = 50;

    private const FALLBACK_UPDATED = '1970-01-01T00:00:00Z';

    /**
     * @throws InvalidArgumentException When $maxEntries is less than 1.
     */
    public function __construct(
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ) {
        if ($this->maxEntries < 1) {
            throw new InvalidArgumentException('Feed maxEntries must be at least 1.');
        }
    }

    /**
     * Render RFC 4287 Atom 1.0 XML via XMLWriter.
     *
     * @param list<FeedEntry> $entries
     */
    public function renderAtom(FeedDescriptor $feed, array $entries): string
    {
        $publicEntries = $this->filterAndValidate($entries);
        $feedUpdated = $this->newestUpdated($publicEntries);

        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('feed');
        $writer->writeAttribute('xmlns', self::ATOM_NS);
        $writer->writeAttribute('xml:lang', $feed->locale);

        $writer->writeElement('id', $this->requireNonEmpty($feed->id, 'Feed id'));
        $writer->writeElement('title', $this->requireNonEmpty($feed->title, 'Feed title'));
        $writer->writeElement('updated', $feedUpdated);

        if ($feed->description !== null && $feed->description !== '') {
            $writer->writeElement('subtitle', $feed->description);
        }

        $this->writeAtomLink($writer, 'self', 'application/atom+xml', $this->validateHttpUrl($feed->atomUrl, 'Atom feed URL'));
        $this->writeAtomLink($writer, 'alternate', 'text/html', $this->validateHttpUrl($feed->homePageUrl, 'Home page URL'));
        $this->writeAtomLink($writer, 'alternate', 'application/feed+json', $this->validateHttpUrl($feed->jsonFeedUrl, 'JSON feed URL'));

        if ($feed->nextAtomUrl !== null && $feed->nextAtomUrl !== '') {
            $this->writeAtomLink($writer, 'next', 'application/atom+xml', $this->validateHttpUrl($feed->nextAtomUrl, 'Next Atom URL'));
        }

        foreach ($publicEntries as $entry) {
            $writer->startElement('entry');
            $writer->writeElement('id', $entry->id);
            $writer->writeElement('title', $entry->title);
            $writer->writeElement('updated', $entry->updatedAt);
            $writer->writeElement('published', $entry->publishedAt);

            $writer->startElement('author');
            $writer->writeElement('name', $entry->authorName);

            if ($entry->authorUrl !== null && $entry->authorUrl !== '') {
                $writer->writeElement('uri', $this->validateHttpUrl($entry->authorUrl, 'Author URL'));
            }

            $writer->endElement();

            $this->writeAtomLink($writer, 'alternate', 'text/html', $entry->htmlUrl);
            $this->writeAtomLink($writer, 'alternate', 'text/markdown', $entry->markdownUrl);

            if ($entry->summary !== null && $entry->summary !== '') {
                $writer->writeElement('summary', $entry->summary);
            }

            $writer->startElement('content');
            $writer->writeAttribute('type', 'html');
            $writer->text($entry->contentHtml);
            $writer->endElement();

            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory(true);
    }

    /**
     * Render JSON Feed 1.1 mirroring the exact same public entries.
     *
     * @param list<FeedEntry> $entries
     */
    public function renderJsonFeed(FeedDescriptor $feed, array $entries): string
    {
        $publicEntries = $this->filterAndValidate($entries);

        $payload = [
            'version' => self::JSON_FEED_VERSION,
            'title' => $this->requireNonEmpty($feed->title, 'Feed title'),
            'home_page_url' => $this->validateHttpUrl($feed->homePageUrl, 'Home page URL'),
            'feed_url' => $this->validateHttpUrl($feed->jsonFeedUrl, 'JSON feed URL'),
            'language' => $feed->locale,
        ];

        if ($feed->description !== null && $feed->description !== '') {
            $payload['description'] = $feed->description;
        }

        if ($feed->nextJsonUrl !== null && $feed->nextJsonUrl !== '') {
            $payload['next_url'] = $this->validateHttpUrl($feed->nextJsonUrl, 'Next JSON feed URL');
        }

        $items = [];

        foreach ($publicEntries as $entry) {
            $author = ['name' => $entry->authorName];

            if ($entry->authorUrl !== null && $entry->authorUrl !== '') {
                $author['url'] = $this->validateHttpUrl($entry->authorUrl, 'Author URL');
            }

            $item = [
                'id' => $entry->id,
                'url' => $entry->htmlUrl,
                'title' => $entry->title,
                'content_html' => $entry->contentHtml,
                'date_published' => $entry->publishedAt,
                'date_modified' => $entry->updatedAt,
                'authors' => [$author],
                'language' => $entry->locale ?? $feed->locale,
                'attachments' => [
                    [
                        'url' => $entry->markdownUrl,
                        'mime_type' => 'text/markdown',
                    ],
                ],
            ];

            if ($entry->summary !== null && $entry->summary !== '') {
                $item['summary'] = $entry->summary;
            }

            $items[] = $item;
        }

        $payload['items'] = $items;

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * Build an Atom HTTP response supporting conditional GET (304 Not Modified).
     *
     * @param list<FeedEntry> $entries
     */
    public function atomResponse(FeedDescriptor $feed, array $entries, ?Request $request = null): Response
    {
        $publicEntries = $this->filterAndValidate($entries);
        $body = $this->renderAtom($feed, $publicEntries);

        return $this->buildConditionalResponse(
            feed: $feed,
            publicEntries: $publicEntries,
            body: $body,
            contentType: 'application/atom+xml; charset=utf-8',
            etagPrefix: 'atom',
            request: $request,
        );
    }

    /**
     * Build a JSON Feed HTTP response supporting conditional GET (304 Not Modified).
     *
     * @param list<FeedEntry> $entries
     */
    public function jsonFeedResponse(FeedDescriptor $feed, array $entries, ?Request $request = null): Response
    {
        $publicEntries = $this->filterAndValidate($entries);
        $body = $this->renderJsonFeed($feed, $publicEntries);

        return $this->buildConditionalResponse(
            feed: $feed,
            publicEntries: $publicEntries,
            body: $body,
            contentType: 'application/feed+json; charset=utf-8',
            etagPrefix: 'jsonfeed',
            request: $request,
        );
    }

    /**
     * HTTP `Link` header advertising both Atom and JSON Feed discovery URLs.
     */
    public function discoveryLinkHeader(FeedDescriptor $feed): string
    {
        $atom = $this->validateHttpUrl($feed->atomUrl, 'Atom feed URL');
        $json = $this->validateHttpUrl($feed->jsonFeedUrl, 'JSON feed URL');

        return sprintf(
            '<%s>; rel="alternate"; type="application/atom+xml", <%s>; rel="alternate"; type="application/feed+json"',
            $atom,
            $json
        );
    }

    /**
     * @param list<FeedEntry> $publicEntries
     */
    private function buildConditionalResponse(
        FeedDescriptor $feed,
        array $publicEntries,
        string $body,
        string $contentType,
        string $etagPrefix,
        ?Request $request,
    ): Response {
        $etag = sprintf('"%s-%s"', $etagPrefix, hash('sha256', $body));
        $newestIso = $this->newestUpdated($publicEntries);
        $lastModifiedDt = new DateTimeImmutable($newestIso);
        $lastModifiedHeader = gmdate('D, d M Y H:i:s', $lastModifiedDt->getTimestamp()) . ' GMT';

        $baseHeaders = [
            'ETag' => $etag,
            'Last-Modified' => $lastModifiedHeader,
            'Cache-Control' => 'public, max-age=300',
            'Link' => $this->discoveryLinkHeader($feed),
        ];

        if ($request !== null && $this->isNotModified($request, $etag, $lastModifiedDt->getTimestamp())) {
            return new Response(304, '', $baseHeaders);
        }

        return new Response(
            status: 200,
            body: $body,
            headers: array_merge($baseHeaders, [
                'Content-Type' => $contentType,
                'Content-Language' => $feed->locale,
                'X-Content-Type-Options' => 'nosniff',
            ]),
        );
    }

    private function isNotModified(Request $request, string $etag, int $lastModifiedTimestamp): bool
    {
        $ifNoneMatch = $request->header('If-None-Match');

        if ($ifNoneMatch !== null && trim($ifNoneMatch) !== '') {
            $trimmed = trim($ifNoneMatch);

            if ($trimmed === '*') {
                return true;
            }

            foreach (explode(',', $trimmed) as $candidate) {
                $normalized = trim($candidate);

                if (str_starts_with($normalized, 'W/')) {
                    $normalized = substr($normalized, 2);
                }

                if ($normalized === $etag) {
                    return true;
                }
            }

            return false;
        }

        $ifModifiedSince = $request->header('If-Modified-Since');

        if ($ifModifiedSince !== null && trim($ifModifiedSince) !== '') {
            $parsed = DateTimeImmutable::createFromFormat(DateTimeInterface::RFC7231, trim($ifModifiedSince));

            if ($parsed !== false && $lastModifiedTimestamp <= $parsed->getTimestamp()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<FeedEntry> $entries
     *
     * @return list<FeedEntry>
     */
    private function filterAndValidate(array $entries): array
    {
        $result = [];
        $seenIds = [];

        foreach ($entries as $entry) {
            if (!$entry->visibility->isPublic()) {
                continue;
            }

            if ($entry->id === '') {
                throw new InvalidArgumentException('Feed entry id must not be empty.');
            }

            if (isset($seenIds[$entry->id])) {
                throw new InvalidArgumentException(sprintf('Duplicate feed entry id "%s".', $entry->id));
            }

            $this->validateTimestamp($entry->updatedAt, 'updatedAt');
            $this->validateTimestamp($entry->publishedAt, 'publishedAt');
            $this->validateHttpUrl($entry->htmlUrl, 'Entry HTML URL');
            $this->validateHttpUrl($entry->markdownUrl, 'Entry Markdown URL');

            $seenIds[$entry->id] = true;
            $result[] = $entry;

            if (count($result) >= $this->maxEntries) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param list<FeedEntry> $entries
     */
    private function newestUpdated(array $entries): string
    {
        $newest = null;

        foreach ($entries as $entry) {
            if ($newest === null || strcmp($entry->updatedAt, $newest) > 0) {
                $newest = $entry->updatedAt;
            }
        }

        return $newest ?? self::FALLBACK_UPDATED;
    }

    private function writeAtomLink(XMLWriter $writer, string $rel, string $type, string $href): void
    {
        $writer->startElement('link');
        $writer->writeAttribute('rel', $rel);
        $writer->writeAttribute('type', $type);
        $writer->writeAttribute('href', $href);
        $writer->endElement();
    }

    private function requireNonEmpty(string $value, string $label): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new InvalidArgumentException(sprintf('%s must not be empty.', $label));
        }

        return $trimmed;
    }

    private function validateHttpUrl(string $url, string $label): string
    {
        if ($url === '' || preg_match('/[\x00-\x1f\x7f\s]/', $url) === 1 || preg_match('#^https?://#i', $url) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a valid http(s) URL, got "%s".', $label, $url));
        }

        return $url;
    }

    private function validateTimestamp(string $timestamp, string $label): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $timestamp) !== 1) {
            throw new InvalidArgumentException(sprintf('Feed entry %s must be RFC 3339, got "%s".', $label, $timestamp));
        }
    }
}
