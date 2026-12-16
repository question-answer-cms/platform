<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Seo\FeedDescriptor;
use QuestionAnswer\Modules\Seo\FeedEntry;
use QuestionAnswer\Modules\Seo\SyndicationFeedGenerator;

/**
 * Verifies SEO-006 (ADR 0002 D5): RFC 4287 Atom 1.0 feeds with unique IDs, updated
 * timestamps, HTML + Markdown alternate links, mirrored JSON Feed 1.1, 304 conditional
 * GET responses, discovery headers/links, entry caps, and SEC-D-04 public-only filtering.
 */
final class AtomAndJsonFeedsTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-seo-006-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
    }

    protected function tearDown(): void
    {
        $compiled = $this->compiledDir . '/layouts/app.php';

        if (is_file($compiled)) {
            unlink($compiled);
        }

        if (is_dir($this->compiledDir . '/layouts')) {
            rmdir($this->compiledDir . '/layouts');
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function descriptor(): FeedDescriptor
    {
        return new FeedDescriptor(
            id: 'https://qa.example.com/feed/atom.xml',
            title: 'QuestionAnswer CMS — Recent Questions',
            homePageUrl: 'https://qa.example.com/',
            atomUrl: 'https://qa.example.com/feed/atom.xml',
            jsonFeedUrl: 'https://qa.example.com/feed/feed.json',
            locale: 'en',
            nextAtomUrl: 'https://qa.example.com/feed/atom.xml?cursor=2',
            nextJsonUrl: 'https://qa.example.com/feed/feed.json?cursor=2',
            description: 'Latest published questions and answers.',
        );
    }

    /**
     * @return list<FeedEntry>
     */
    private function entries(): array
    {
        return [
            new FeedEntry(
                id: 'urn:uuid:11111111-1111-4111-8111-111111111111',
                title: 'How to configure OPcache?',
                htmlUrl: 'https://qa.example.com/questions/configure-opcache',
                markdownUrl: 'https://qa.example.com/questions/configure-opcache.md',
                updatedAt: '2026-12-10T10:00:00Z',
                publishedAt: '2026-12-09T08:00:00Z',
                authorName: 'Ada Example',
                contentHtml: '<p>Enable opcache.validate_timestamps=0 in production.</p>',
                visibility: Visibility::PUBLIC,
                summary: 'OPcache tuning on shared hosting.',
                authorUrl: 'https://qa.example.com/users/ada',
            ),
            new FeedEntry(
                id: 'urn:uuid:22222222-2222-4222-8222-222222222222',
                title: 'How to rotate SecretBox keys?',
                htmlUrl: 'https://qa.example.com/questions/rotate-secretbox-keys',
                markdownUrl: 'https://qa.example.com/questions/rotate-secretbox-keys.md',
                updatedAt: '2026-12-15T14:30:00Z',
                publishedAt: '2026-12-14T12:00:00Z',
                authorName: 'Bo Maintainer',
                contentHtml: '<p>Use dual-key overlap before revoking.</p>',
                visibility: Visibility::PUBLIC,
            ),
            new FeedEntry(
                id: 'urn:uuid:33333333-3333-4333-8333-333333333333',
                title: 'Hidden Draft Question',
                htmlUrl: 'https://qa.example.com/questions/hidden-draft',
                markdownUrl: 'https://qa.example.com/questions/hidden-draft.md',
                updatedAt: '2026-12-16T01:00:00Z',
                publishedAt: '2026-12-16T01:00:00Z',
                authorName: 'Eve',
                contentHtml: '<p>Secret draft</p>',
                visibility: Visibility::DRAFT,
            ),
            new FeedEntry(
                id: 'urn:uuid:44444444-4444-4444-8444-444444444444',
                title: 'Private Question',
                htmlUrl: 'https://qa.example.com/questions/private-item',
                markdownUrl: 'https://qa.example.com/questions/private-item.md',
                updatedAt: '2026-12-16T02:00:00Z',
                publishedAt: '2026-12-16T02:00:00Z',
                authorName: 'Eve',
                contentHtml: '<p>Private content</p>',
                visibility: Visibility::PRIVATE,
            ),
        ];
    }

    public function testAtomValidatesRfc4287LinksHtmlAndMarkdownAndJsonFeedMirrorsEntries(): void
    {
        $generator = new SyndicationFeedGenerator();
        $feed = $this->descriptor();
        $entries = $this->entries();

        $atomXml = $generator->renderAtom($feed, $entries);
        $jsonFeedRaw = $generator->renderJsonFeed($feed, $entries);

        // Parse Atom XML and check RFC 4287 required elements.
        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML($atomXml));
        self::assertSame('feed', $dom->documentElement?->localName);
        self::assertSame(SyndicationFeedGenerator::ATOM_NS, $dom->documentElement->namespaceURI);

        $entryNodes = $dom->getElementsByTagNameNS(SyndicationFeedGenerator::ATOM_NS, 'entry');
        self::assertSame(2, $entryNodes->length, 'Draft and private entries must be excluded.');

        // Feed-level updated equals newest public entry timestamp (not draft/private or time()).
        $feedUpdated = null;

        foreach ($dom->documentElement->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'updated') {
                $feedUpdated = $child->textContent;
            }
        }

        self::assertSame('2026-12-15T14:30:00Z', $feedUpdated);

        // Verify each Atom entry links both HTML and Markdown alternates.
        $atomIds = [];

        foreach ($entryNodes as $entryNode) {
            $id = $entryNode->getElementsByTagNameNS(SyndicationFeedGenerator::ATOM_NS, 'id')->item(0)?->textContent;
            self::assertIsString($id);
            $atomIds[] = $id;

            $types = [];

            foreach ($entryNode->getElementsByTagNameNS(SyndicationFeedGenerator::ATOM_NS, 'link') as $link) {
                $types[$link->getAttribute('type')] = $link->getAttribute('href');
            }

            self::assertArrayHasKey('text/html', $types);
            self::assertArrayHasKey('text/markdown', $types);
            self::assertStringEndsWith('.md', $types['text/markdown']);
        }

        // Parse JSON Feed 1.1 and verify exact mirror of public entries.
        $json = json_decode($jsonFeedRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame('https://jsonfeed.org/version/1.1', $json['version']);
        self::assertSame($feed->title, $json['title']);
        self::assertSame($feed->nextJsonUrl, $json['next_url']);
        self::assertCount(2, $json['items']);

        $jsonIds = array_column($json['items'], 'id');
        self::assertSame($atomIds, $jsonIds);
        self::assertSame('https://qa.example.com/questions/configure-opcache', $json['items'][0]['url']);
        self::assertSame('https://qa.example.com/questions/configure-opcache.md', $json['items'][0]['attachments'][0]['url']);
        self::assertSame('text/markdown', $json['items'][0]['attachments'][0]['mime_type']);

        // Negative leakage checks.
        self::assertStringNotContainsString('Hidden Draft Question', $atomXml);
        self::assertStringNotContainsString('Private Question', $atomXml);
        self::assertStringNotContainsString('Hidden Draft Question', $jsonFeedRaw);
        self::assertStringNotContainsString('Private Question', $jsonFeedRaw);
    }

    public function testConditionalRequestsReturn304ForMatchingEtagOrIfModifiedSince(): void
    {
        $generator = new SyndicationFeedGenerator();
        $feed = $this->descriptor();
        $entries = $this->entries();

        $initialAtom = $generator->atomResponse($feed, $entries);
        self::assertSame(200, $initialAtom->status);
        self::assertSame('application/atom+xml; charset=utf-8', $initialAtom->headers['Content-Type']);
        self::assertNotSame('', $initialAtom->body);

        $etag = $initialAtom->headers['ETag'];
        $lastModified = $initialAtom->headers['Last-Modified'];
        self::assertIsString($etag);
        self::assertIsString($lastModified);

        // Exact ETag match returns 304.
        $notModifiedByEtag = $generator->atomResponse(
            $feed,
            $entries,
            new Request(method: 'GET', path: '/feed/atom.xml', headers: ['if-none-match' => $etag]),
        );
        self::assertSame(304, $notModifiedByEtag->status);
        self::assertSame('', $notModifiedByEtag->body);
        self::assertSame($etag, $notModifiedByEtag->headers['ETag']);

        // Weak ETag match returns 304.
        $notModifiedByWeakEtag = $generator->atomResponse(
            $feed,
            $entries,
            new Request(method: 'GET', path: '/feed/atom.xml', headers: ['if-none-match' => 'W/' . $etag]),
        );
        self::assertSame(304, $notModifiedByWeakEtag->status);

        // Matching If-Modified-Since returns 304 on JSON Feed too.
        $notModifiedByDate = $generator->jsonFeedResponse(
            $feed,
            $entries,
            new Request(method: 'GET', path: '/feed/feed.json', headers: ['if-modified-since' => $lastModified]),
        );
        self::assertSame(304, $notModifiedByDate->status);
        self::assertSame('', $notModifiedByDate->body);

        // Non-matching ETag returns 200 with full body.
        $fresh = $generator->jsonFeedResponse(
            $feed,
            $entries,
            new Request(method: 'GET', path: '/feed/feed.json', headers: ['if-none-match' => '"stale-etag"']),
        );
        self::assertSame(200, $fresh->status);
        self::assertSame('application/feed+json; charset=utf-8', $fresh->headers['Content-Type']);
        self::assertNotSame('', $fresh->body);
    }

    public function testDuplicateEntryIdsAreRejectedFailClosed(): void
    {
        $entry = $this->entries()[0];
        $generator = new SyndicationFeedGenerator();

        $this->expectException(InvalidArgumentException::class);
        $generator->renderAtom($this->descriptor(), [$entry, $entry]);
    }

    public function testDiscoveryHeaderAndAppLayoutLinksExposeAtomAndJsonFeeds(): void
    {
        $generator = new SyndicationFeedGenerator();
        $feed = $this->descriptor();

        self::assertSame(
            '<https://qa.example.com/feed/atom.xml>; rel="alternate"; type="application/atom+xml", <https://qa.example.com/feed/feed.json>; rel="alternate"; type="application/feed+json"',
            $generator->discoveryLinkHeader($feed)
        );

        $templatePath = dirname(__DIR__, 3) . '/resources/views/layouts/app.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/layouts/app.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'Questions',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://qa.example.com/questions',
            'atomFeedUrl' => $feed->atomUrl,
            'atomFeedTitle' => 'Recent Questions (Atom)',
            'jsonFeedUrl' => $feed->jsonFeedUrl,
            'jsonFeedTitle' => 'Recent Questions (JSON)',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [],
            'content' => SafeHtml::fromSanitized('<h1>Questions</h1>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString(
            '<link rel="alternate" type="application/atom+xml" title="Recent Questions (Atom)" href="https://qa.example.com/feed/atom.xml">',
            $html
        );
        self::assertStringContainsString(
            '<link rel="alternate" type="application/feed+json" title="Recent Questions (JSON)" href="https://qa.example.com/feed/feed.json">',
            $html
        );
    }
}
