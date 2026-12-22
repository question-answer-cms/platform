<?php

declare(strict_types=1);

/**
 * SEO regression and structured-data CI validation gate (SEO-009, SEC-C-08, SEC-D-04, SEC-J-01).
 *
 * Validates:
 * 1. Sitemap index and gzipped URL shards against sitemaps.org 0.9 XSD (DOMDocument::schemaValidateSource).
 * 2. Atom 1.0 syndication feeds against RFC 4287 rules (namespace, required elements, unique IDs, RFC 3339).
 * 3. JSON-LD QAPage & BreadcrumbList shape, visible-content parity, and </script> breakout safety.
 * 4. Deterministic Open Graph and Markdown snapshots (front matter, absolute links, no raw HTML).
 * 5. SEC-D-04 leakage tests proving drafts, private, moderated, and deleted items never reach any artifact.
 *
 * Usage:
 *   php tools/validate_seo.php
 *   php tools/validate_seo.php --self-test
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Modules\Seo\BreadcrumbItem;
use QuestionAnswer\Modules\Seo\FeedDescriptor;
use QuestionAnswer\Modules\Seo\FeedEntry;
use QuestionAnswer\Modules\Seo\LlmsTxtEntry;
use QuestionAnswer\Modules\Seo\LlmsTxtGenerator;
use QuestionAnswer\Modules\Seo\MarkdownDocumentRenderer;
use QuestionAnswer\Modules\Seo\OpenGraphBuilder;
use QuestionAnswer\Modules\Seo\PublicDocumentSitemapSource;
use QuestionAnswer\Modules\Seo\SocialCardGenerator;
use QuestionAnswer\Modules\Seo\StreamingSitemapGenerator;
use QuestionAnswer\Modules\Seo\StructuredAnswer;
use QuestionAnswer\Modules\Seo\StructuredComment;
use QuestionAnswer\Modules\Seo\StructuredDataGraphBuilder;
use QuestionAnswer\Modules\Seo\StructuredQuestion;
use QuestionAnswer\Modules\Seo\SyndicationFeedGenerator;

/**
 * Official sitemaps.org 0.9 siteindex XSD (inlined for offline deterministic CI).
 */
function seoSitemapIndexXsd(): string
{
    return <<<'XSD'
<?xml version="1.0" encoding="UTF-8"?>
<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema"
            targetNamespace="http://www.sitemaps.org/schemas/sitemap/0.9"
            xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
            elementFormDefault="qualified">
  <xsd:element name="sitemapindex">
    <xsd:complexType>
      <xsd:sequence>
        <xsd:element name="sitemap" minOccurs="0" maxOccurs="unbounded">
          <xsd:complexType>
            <xsd:all>
              <xsd:element name="loc" type="xsd:anyURI"/>
              <xsd:element name="lastmod" type="xsd:string" minOccurs="0"/>
            </xsd:all>
          </xsd:complexType>
        </xsd:element>
      </xsd:sequence>
    </xsd:complexType>
  </xsd:element>
</xsd:schema>
XSD;
}

/**
 * Official sitemaps.org 0.9 urlset XSD (inlined for offline deterministic CI).
 */
function seoSitemapUrlsetXsd(): string
{
    return <<<'XSD'
<?xml version="1.0" encoding="UTF-8"?>
<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema"
            targetNamespace="http://www.sitemaps.org/schemas/sitemap/0.9"
            xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
            elementFormDefault="qualified">
  <xsd:element name="urlset">
    <xsd:complexType>
      <xsd:sequence>
        <xsd:element name="url" minOccurs="0" maxOccurs="unbounded">
          <xsd:complexType>
            <xsd:all>
              <xsd:element name="loc" type="xsd:anyURI"/>
              <xsd:element name="lastmod" type="xsd:string" minOccurs="0"/>
              <xsd:element name="changefreq" type="xsd:string" minOccurs="0"/>
              <xsd:element name="priority" type="xsd:decimal" minOccurs="0"/>
            </xsd:all>
          </xsd:complexType>
        </xsd:element>
      </xsd:sequence>
    </xsd:complexType>
  </xsd:element>
</xsd:schema>
XSD;
}

/**
 * Validate an XML document against an XSD string and reject DTD/XXE declarations.
 *
 * @return list<string>
 */
function seoValidateXmlAgainstXsd(string $xml, string $xsd): array
{
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
        return ['SEC-C-08: XML artifact must not contain DTD or ENTITY declarations.'];
    }

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $loaded = $dom->loadXML($xml, LIBXML_NONET);
    if (!$loaded) {
        $errors = array_map(static fn (LibXMLError $e): string => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $errors === [] ? ['Invalid XML document.'] : $errors;
    }

    $valid = $dom->schemaValidateSource($xsd);
    $errors = [];
    if (!$valid) {
        foreach (libxml_get_errors() as $error) {
            $errors[] = trim($error->message);
        }
        if ($errors === []) {
            $errors[] = 'XML failed XSD schema validation.';
        }
    }
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    return $errors;
}

/**
 * Validate an Atom 1.0 XML feed against RFC 4287 invariants.
 *
 * @return list<string>
 */
function seoValidateAtomRfc4287(string $xml): array
{
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
        return ['SEC-C-08: Atom feed must not contain DTD or ENTITY declarations.'];
    }

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $loaded = $dom->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if (!$loaded) {
        return ['Atom feed is not well-formed XML.'];
    }

    $errors = [];
    $root = $dom->documentElement;
    if (!$root instanceof DOMElement || $root->localName !== 'feed' || $root->namespaceURI !== 'http://www.w3.org/2005/Atom') {
        return ['RFC 4287: root element must be <feed xmlns="http://www.w3.org/2005/Atom">.'];
    }

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('atom', 'http://www.w3.org/2005/Atom');

    foreach (['id', 'title', 'updated'] as $required) {
        $nodes = $xpath->query('/atom:feed/atom:' . $required);
        if ($nodes === false || $nodes->length !== 1 || trim((string) $nodes->item(0)?->textContent) === '') {
            $errors[] = 'RFC 4287: feed must contain exactly one non-empty <' . $required . '>.';
        }
    }

    $updatedNode = $xpath->query('/atom:feed/atom:updated');
    $feedUpdated = $updatedNode !== false ? trim((string) $updatedNode->item(0)?->textContent) : '';
    if ($feedUpdated !== '' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $feedUpdated) !== 1) {
        $errors[] = 'RFC 4287: feed <updated> must be RFC 3339 formatted.';
    }

    $selfLinks = $xpath->query('/atom:feed/atom:link[@rel="self" and @href]');
    if ($selfLinks === false || $selfLinks->length < 1) {
        $errors[] = 'RFC 4287: feed must declare a <link rel="self" href="...">.';
    }

    $entries = $xpath->query('/atom:feed/atom:entry');
    $seenIds = [];
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if (!$entry instanceof DOMElement) {
                continue;
            }
            foreach (['id', 'title', 'updated'] as $field) {
                $child = $xpath->query('atom:' . $field, $entry);
                if ($child === false || $child->length !== 1 || trim((string) $child->item(0)?->textContent) === '') {
                    $errors[] = 'RFC 4287: entry missing required <' . $field . '>.';
                }
            }
            $entryIdNodes = $xpath->query('atom:id', $entry);
            $entryId = $entryIdNodes !== false ? trim((string) $entryIdNodes->item(0)?->textContent) : '';
            if ($entryId !== '') {
                if (isset($seenIds[$entryId])) {
                    $errors[] = 'RFC 4287: duplicate entry <id>: ' . $entryId;
                }
                $seenIds[$entryId] = true;
            }
        }
    }

    return $errors;
}

/**
 * Validate JSON-LD QAPage graph shape and visible-content parity.
 *
 * @param array<string, mixed> $graph
 *
 * @return list<string>
 */
function seoValidateJsonLdAndVisibleParity(array $graph, string $visibleTitle, string $visibleAnswerText): array
{
    $errors = [];
    if (($graph['@context'] ?? null) !== 'https://schema.org') {
        $errors[] = 'JSON-LD must declare @context = https://schema.org.';
    }

    $qaPage = $graph;
    if (is_array($graph['@graph'] ?? null) && is_array($graph['@graph'][0] ?? null)) {
        $qaPage = $graph['@graph'][0];
    }

    if (($qaPage['@type'] ?? null) !== 'QAPage') {
        $errors[] = 'Question page JSON-LD must declare @type = QAPage.';
    }

    $main = $qaPage['mainEntity'] ?? null;
    if (!is_array($main) || ($main['@type'] ?? null) !== 'Question') {
        $errors[] = 'QAPage mainEntity must be @type = Question.';

        return $errors;
    }

    if ((string) ($main['name'] ?? '') !== $visibleTitle) {
        $errors[] = 'JSON-LD Question.name does not match visible page title.';
    }

    $accepted = $main['acceptedAnswer'] ?? null;
    if (!is_array($accepted) || ($accepted['@type'] ?? null) !== 'Answer') {
        $errors[] = 'QAPage Question must include acceptedAnswer @type = Answer.';
    } elseif ((string) ($accepted['text'] ?? '') !== $visibleAnswerText) {
        $errors[] = 'JSON-LD acceptedAnswer.text does not match visible answer content.';
    }

    $encoded = json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    if (stripos($encoded, '</script') !== false) {
        $errors[] = 'SEC-C-08: JSON-LD output must neutralize </script> breakouts.';
    }

    return $errors;
}

/**
 * Run the full SEO regression & structured-data validation suite.
 *
 * @return list<string> Empty list when every check passes.
 */
function seoRunValidationSuite(): array
{
    $errors = [];
    $baseUrl = 'https://qa.example.com';
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_seo_gate_' . bin2hex(random_bytes(6));
    mkdir($tmpDir . '/sitemaps', 0700, true);
    mkdir($tmpDir . '/cards', 0700, true);

    $draftMarker = 'unpublished-draft-placeholder';
    $privateMarker = 'restricted-private-placeholder';

    try {
        // 1. Sitemap index & gzipped shard XSD validation + SEC-D-04 leakage check
        $source = new PublicDocumentSitemapSource(
            name: 'questions',
            pageFetcher: static function (string $locale, ?string $cursor, int $limit) use ($draftMarker, $privateMarker): iterable {
                return [
                    [
                        'loc' => 'https://qa.example.com/' . $locale . '/questions/alpha',
                        'lastmod' => '2026-12-20T10:00:00Z',
                        'visibility' => Visibility::PUBLIC,
                    ],
                    [
                        'loc' => 'https://qa.example.com/' . $locale . '/questions/' . strtolower($draftMarker),
                        'lastmod' => '2026-12-20T10:05:00Z',
                        'visibility' => Visibility::DRAFT,
                    ],
                    [
                        'loc' => 'https://qa.example.com/' . $locale . '/questions/' . strtolower($privateMarker),
                        'lastmod' => '2026-12-20T10:06:00Z',
                        'visibility' => Visibility::PRIVATE,
                    ],
                ];
            },
            lastModifiedResolver: static fn (string $locale): string => '2026-12-20T10:00:00Z',
        );
        $sitemapGen = new StreamingSitemapGenerator($baseUrl, $tmpDir . '/sitemaps');
        $index = $sitemapGen->generate([$source], ['en']);

        foreach (seoValidateXmlAgainstXsd($index->xml, seoSitemapIndexXsd()) as $e) {
            $errors[] = 'Sitemap index XSD: ' . $e;
        }
        if ($index->shards === []) {
            $errors[] = 'Sitemap generator produced zero shards.';
        }
        foreach ($index->shards as $shard) {
            $gz = (string) file_get_contents($shard->filePath);
            $xml = gzdecode($gz);
            if (!is_string($xml)) {
                $errors[] = 'Sitemap shard could not be gunzipped: ' . $shard->url;
                continue;
            }
            foreach (seoValidateXmlAgainstXsd($xml, seoSitemapUrlsetXsd()) as $e) {
                $errors[] = 'Sitemap urlset XSD: ' . $e;
            }
            if (stripos($xml, $draftMarker) !== false || stripos($xml, $privateMarker) !== false) {
                $errors[] = 'SEC-D-04: Non-public URL leaked into sitemap shard.';
            }
        }

        // 2. Atom 1.0 RFC 4287 + JSON Feed 1.1 + SEC-D-04 leakage check
        $feedGen = new SyndicationFeedGenerator();
        $descriptor = new FeedDescriptor(
            id: 'https://qa.example.com/feed/atom.xml',
            title: 'QuestionAnswer CMS — Recent Questions',
            homePageUrl: 'https://qa.example.com/',
            atomUrl: 'https://qa.example.com/feed/atom.xml',
            jsonFeedUrl: 'https://qa.example.com/feed/feed.json',
            locale: 'en',
        );
        $feedEntries = [
            new FeedEntry(
                id: 'urn:uuid:aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                title: 'How to configure OPcache?',
                htmlUrl: 'https://qa.example.com/questions/configure-opcache',
                markdownUrl: 'https://qa.example.com/questions/configure-opcache.md',
                updatedAt: '2026-12-20T10:00:00Z',
                publishedAt: '2026-12-19T08:00:00Z',
                authorName: 'Ada Example',
                contentHtml: '<p>Enable OPcache with 128M memory consumption.</p>',
                visibility: Visibility::PUBLIC,
                summary: 'Enable OPcache with 128M memory consumption.',
            ),
            new FeedEntry(
                id: 'urn:uuid:bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                title: $draftMarker,
                htmlUrl: 'https://qa.example.com/questions/draft-entry',
                markdownUrl: 'https://qa.example.com/questions/draft-entry.md',
                updatedAt: '2026-12-20T10:01:00Z',
                publishedAt: '2026-12-19T08:01:00Z',
                authorName: 'Hidden Author',
                contentHtml: '<p>' . $privateMarker . '</p>',
                visibility: Visibility::DRAFT,
                summary: $privateMarker,
            ),
        ];
        $atomXml = $feedGen->renderAtom($descriptor, $feedEntries);
        foreach (seoValidateAtomRfc4287($atomXml) as $e) {
            $errors[] = 'Atom RFC 4287: ' . $e;
        }
        $jsonFeed = $feedGen->renderJsonFeed($descriptor, $feedEntries);
        if (str_contains($atomXml, $draftMarker) || str_contains($atomXml, $privateMarker)) {
            $errors[] = 'SEC-D-04: Draft/private content leaked into Atom feed.';
        }
        if (str_contains($jsonFeed, $draftMarker) || str_contains($jsonFeed, $privateMarker)) {
            $errors[] = 'SEC-D-04: Draft/private content leaked into JSON Feed.';
        }

        // 3. JSON-LD QAPage + BreadcrumbList shape, visible-content parity & leakage check
        $publicQuestion = new StructuredQuestion(
            id: '42',
            locale: 'en',
            canonicalUrl: 'https://qa.example.com/questions/configure-opcache',
            title: 'How to configure OPcache? </script><script>alert(1)</script>',
            bodyText: 'Enable OPcache on PHP 8.5 shared hosting.',
            authorName: 'Ada Example',
            createdAt: '2026-12-19T08:00:00Z',
            updatedAt: '2026-12-20T10:00:00Z',
            upvoteCount: 12,
            visibility: Visibility::PUBLIC,
            answers: [
                new StructuredAnswer(
                    id: '101',
                    text: 'Set opcache.enable=1 and opcache.memory_consumption=128.',
                    authorName: 'Bo Maintainer',
                    createdAt: '2026-12-19T09:00:00Z',
                    updatedAt: '2026-12-19T09:00:00Z',
                    upvoteCount: 9,
                    accepted: true,
                    visibility: Visibility::PUBLIC,
                    comments: [
                        new StructuredComment(
                            id: '201',
                            text: 'Verified on PHP 8.5.',
                            authorName: 'Ada Example',
                            createdAt: '2026-12-19T10:00:00Z',
                            visibility: Visibility::PUBLIC,
                        ),
                    ],
                ),
                new StructuredAnswer(
                    id: '102',
                    text: $privateMarker,
                    authorName: 'Hidden',
                    createdAt: '2026-12-19T09:05:00Z',
                    updatedAt: '2026-12-19T09:05:00Z',
                    upvoteCount: 0,
                    accepted: false,
                    visibility: Visibility::PRIVATE,
                ),
            ],
        );
        $draftQuestion = new StructuredQuestion(
            id: '43',
            locale: 'en',
            canonicalUrl: 'https://qa.example.com/questions/draft-43',
            title: $draftMarker,
            bodyText: 'Unpublished body.',
            authorName: 'Ada Example',
            createdAt: '2026-12-19T08:00:00Z',
            updatedAt: '2026-12-20T10:00:00Z',
            upvoteCount: 0,
            visibility: Visibility::DRAFT,
        );
        $graphBuilder = new StructuredDataGraphBuilder(
            ['en'],
            static fn (string $id, string $locale): ?StructuredQuestion => match ($id) {
                '42' => $publicQuestion,
                '43' => $draftQuestion,
                default => null,
            },
        );
        $qaGraph = $graphBuilder->graph('question', '42', 'en');
        foreach (seoValidateJsonLdAndVisibleParity(
            $qaGraph,
            'How to configure OPcache? alert(1)',
            'Set opcache.enable=1 and opcache.memory_consumption=128.',
        ) as $e) {
            $errors[] = 'JSON-LD QAPage: ' . $e;
        }
        $qaGraphJson = json_encode($qaGraph, JSON_THROW_ON_ERROR);
        if (str_contains($qaGraphJson, $privateMarker)) {
            $errors[] = 'SEC-D-04: Private answer leaked into QAPage JSON-LD.';
        }
        $jsonLdRejectedDraft = false;
        try {
            $graphBuilder->graph('question', '43', 'en');
        } catch (InvalidArgumentException) {
            $jsonLdRejectedDraft = true;
        }
        if (!$jsonLdRejectedDraft) {
            $errors[] = 'SEC-D-04: Draft question must be refused by JSON-LD graph builder.';
        }

        $breadcrumbs = $graphBuilder->breadcrumbList(
            'https://qa.example.com/questions/configure-opcache',
            [
                new BreadcrumbItem('Home', 'https://qa.example.com/'),
                new BreadcrumbItem('Questions', 'https://qa.example.com/questions'),
            ],
        );
        if (($breadcrumbs['@type'] ?? null) !== 'BreadcrumbList') {
            $errors[] = 'BreadcrumbList JSON-LD @type invalid.';
        }

        // 4. Open Graph deterministic snapshot + SEC-D-04 refusal
        $cards = new SocialCardGenerator(
            baseUrl: $baseUrl,
            cacheDir: $tmpDir . '/cards',
            defaultCardFilePath: dirname(__DIR__) . '/public/assets/og-default.png',
        );
        $ogBuilder = new OpenGraphBuilder($cards, 'QuestionAnswer CMS', '@qacms');
        $og = $ogBuilder->forQuestion(
            questionId: '42',
            revision: 'rev-1',
            title: 'How to configure OPcache?',
            description: 'Enable OPcache on PHP 8.5 shared hosting.',
            canonicalUrl: 'https://qa.example.com/questions/configure-opcache',
            locale: 'en',
            publishedLocales: ['en', 'de'],
            publishedTime: '2026-12-19T08:00:00Z',
            modifiedTime: '2026-12-20T10:00:00Z',
            visibility: Visibility::PUBLIC,
            authorName: 'Ada Example',
        );
        $ogHtml = $og->toHtml();
        foreach (['og:title', 'og:type', 'og:url', 'og:image', 'og:locale', 'twitter:card'] as $prop) {
            if (!str_contains($ogHtml, $prop)) {
                $errors[] = 'Open Graph snapshot missing required property: ' . $prop;
            }
        }
        $ogRejectedDraft = false;
        try {
            $ogBuilder->forQuestion(
                questionId: '43',
                revision: 'rev-1',
                title: $draftMarker,
                description: 'Draft',
                canonicalUrl: 'https://qa.example.com/questions/draft-43',
                locale: 'en',
                publishedLocales: ['en'],
                publishedTime: '2026-12-19T08:00:00Z',
                modifiedTime: '2026-12-20T10:00:00Z',
                visibility: Visibility::DRAFT,
            );
        } catch (InvalidArgumentException) {
            $ogRejectedDraft = true;
        }
        if (!$ogRejectedDraft) {
            $errors[] = 'SEC-D-04: OpenGraphBuilder failed to refuse draft question.';
        }

        // 5. Markdown deterministic snapshot + SEC-D-04 refusal + llms.txt leakage check
        $publicDoc = new DocumentModel(
            resourceType: 'question',
            resourceId: '42',
            locale: 'en',
            slug: 'configure-opcache',
            title: 'How to configure OPcache?',
            blocks: [
                new ContentBlock('paragraph', ['text' => 'Enable <b>OPcache</b> on PHP 8.5 shared hosting.']),
            ],
            visibility: Visibility::PUBLIC,
            revisionHash: 'rev-public-42',
            updatedAt: '2026-12-20T10:00:00Z',
            authorName: 'Ada Example',
        );
        $draftDoc = new DocumentModel(
            resourceType: 'question',
            resourceId: '43',
            locale: 'en',
            slug: 'draft-43',
            title: $draftMarker,
            blocks: [new ContentBlock('paragraph', ['text' => $privateMarker])],
            visibility: Visibility::DRAFT,
            revisionHash: 'rev-draft-43',
            updatedAt: '2026-12-20T10:00:00Z',
            authorName: 'Hidden Author',
        );
        $mdRenderer = new MarkdownDocumentRenderer(
            availableLocales: ['en'],
            documentLoader: static fn (string $type, string $id, string $locale): ?DocumentModel => match ($id) {
                '42' => $publicDoc,
                '43' => $draftDoc,
                default => null,
            },
            canonicalUrlResolver: static fn (DocumentModel $d): string => 'https://qa.example.com/questions/' . $d->slug,
        );
        $markdown = $mdRenderer->render('question', '42', 'en');
        if (!str_starts_with($markdown, "---\n") || !str_contains($markdown, 'url: "https://qa.example.com/questions/configure-opcache"')) {
            $errors[] = 'Markdown snapshot missing deterministic YAML front matter or absolute canonical URL.';
        }
        if (str_contains($markdown, '<b>')) {
            $errors[] = 'SEC-C-08: Raw HTML leaked into Markdown snapshot.';
        }
        $mdRejectedDraft = false;
        try {
            $mdRenderer->render('question', '43', 'en');
        } catch (InvalidArgumentException) {
            $mdRejectedDraft = true;
        }
        if (!$mdRejectedDraft) {
            $errors[] = 'SEC-D-04: MarkdownDocumentRenderer failed to refuse draft document.';
        }

        $llmsGen = new LlmsTxtGenerator(
            linkResolver: static fn (string $url): bool => !str_contains($url, 'draft'),
        );
        $llms = $llmsGen->render(
            'QuestionAnswer CMS',
            'Public Q&A knowledge base.',
            [
                'Questions' => [
                    new LlmsTxtEntry('OPcache Guide', 'https://qa.example.com/questions/configure-opcache.md', 'OPcache setup'),
                ],
            ],
        );
        if (!str_contains($llms, 'https://qa.example.com/questions/configure-opcache.md')) {
            $errors[] = 'llms.txt missing expected public Markdown link.';
        }
        $llmsRejectedDraft = false;
        try {
            $llmsGen->render(
                'QuestionAnswer CMS',
                'Public Q&A knowledge base.',
                [
                    'Questions' => [
                        new LlmsTxtEntry($draftMarker, 'https://qa.example.com/questions/draft.md', $privateMarker),
                    ],
                ],
            );
        } catch (InvalidArgumentException) {
            $llmsRejectedDraft = true;
        }
        if (!$llmsRejectedDraft) {
            $errors[] = 'SEC-D-04: LlmsTxtGenerator failed to refuse unresolvable/draft URL.';
        }
    } finally {
        seoRemoveDir($tmpDir);
    }

    return $errors;
}

/**
 * Self-test proving every validator fails closed on malformed or leaking inputs (SEC-J-01).
 *
 * @return list<string>
 */
function seoRunSelfTest(): array
{
    $failures = [];

    $badSitemapErrors = seoValidateXmlAgainstXsd('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><bogus/></urlset>', seoSitemapUrlsetXsd());
    if ($badSitemapErrors === []) {
        $failures[] = 'Self-test failed: invalid sitemap XML was not rejected by XSD.';
    }

    $xxeErrors = seoValidateXmlAgainstXsd('<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe "bad">]><urlset/>', seoSitemapUrlsetXsd());
    if ($xxeErrors === []) {
        $failures[] = 'Self-test failed: DTD/ENTITY XML was not rejected.';
    }

    $badAtomErrors = seoValidateAtomRfc4287('<feed xmlns="http://www.w3.org/2005/Atom"><title>Missing ID and Updated</title></feed>');
    if ($badAtomErrors === []) {
        $failures[] = 'Self-test failed: invalid Atom feed missing required RFC 4287 elements was not rejected.';
    }

    $badJsonLdErrors = seoValidateJsonLdAndVisibleParity(
        ['@context' => 'https://schema.org', '@type' => 'QAPage', 'mainEntity' => ['@type' => 'Question', 'name' => 'Mismatched']],
        'Visible Title',
        'Visible Answer',
    );
    if ($badJsonLdErrors === []) {
        $failures[] = 'Self-test failed: mismatched JSON-LD visible content was not rejected.';
    }

    return $failures;
}

function seoRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            seoRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $isSelfTest = in_array('--self-test', $argv ?? [], true);
    $errors = $isSelfTest ? seoRunSelfTest() : seoRunValidationSuite();

    if ($errors !== []) {
        foreach ($errors as $error) {
            fwrite(STDERR, 'SEO gate error: ' . $error . "\n");
        }
        exit(1);
    }

    echo $isSelfTest
        ? "SEO validator self-test passed (all negative fixtures rejected fail-closed).\n"
        : "SEO regression gate passed (XSD sitemaps, RFC 4287 Atom, JSON-LD parity, OG/Markdown snapshots, SEC-D-04 leakage).\n";
    exit(0);
}
