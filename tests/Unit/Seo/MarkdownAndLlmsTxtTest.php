<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Seo\LlmsTxtEntry;
use QuestionAnswer\Modules\Seo\LlmsTxtGenerator;
use QuestionAnswer\Modules\Seo\MarkdownDocumentRenderer;

/**
 * Verifies SEO-007 (ADR 0002 D1, D8, D9): deterministic Markdown with front matter,
 * .md responses carrying noindex and canonical to HTML, raw HTML dropping, link scheme
 * restriction, bidi stripping, non-public refusal (SEC-D-04), and llms.txt v2 generation.
 */
final class MarkdownAndLlmsTxtTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-seo-007-' . bin2hex(random_bytes(8));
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

    private function sampleDocument(Visibility $visibility = Visibility::PUBLIC): DocumentModel
    {
        return new DocumentModel(
            resourceType: 'question',
            resourceId: '42',
            locale: 'en',
            slug: 'rotate-db-credentials',
            title: "How do I rotate \u{202E}DB credentials? <script>alert(1)</script>",
            blocks: [
                new ContentBlock('paragraph', ['text' => 'Use <b>SecretBox</b> dual-key overlap.']),
                new ContentBlock('heading', ['level' => 2, 'text' => 'Accepted answer']),
                new ContentBlock('list', ['ordered' => true, 'items' => ['Add new key', 'Deploy', 'Revoke old key']]),
                new ContentBlock('code', ['language' => 'php', 'code' => "<?php\n// ``` embedded fence\necho 'ok';"]),
                new ContentBlock('table', [
                    'headers' => ['Step', 'Downtime'],
                    'rows' => [['Overlap', '0s']],
                ]),
                new ContentBlock('link', ['label' => 'Safe docs', 'url' => 'https://docs.example.com/keys']),
                new ContentBlock('link', ['label' => 'Unsafe JS', 'url' => 'javascript:alert(1)']),
                new ContentBlock('link', ['label' => 'Unsafe Data', 'url' => 'data:text/html,<script>alert(1)</script>']),
                new ContentBlock('raw_html', ['html' => '<iframe src="https://evil.example"></iframe>']),
            ],
            visibility: $visibility,
            revisionHash: 'rev-abc123',
            updatedAt: '2026-11-20T09:12:00Z',
            authorName: 'Ada Example',
            sources: [
                'https://docs.example.com/secretbox',
                'mailto:security@example.com',
                'javascript:evil()',
            ],
        );
    }

    private function renderer(DocumentModel $doc): MarkdownDocumentRenderer
    {
        return new MarkdownDocumentRenderer(
            availableLocales: ['en', 'de'],
            documentLoader: static fn (string $type, string $id, string $locale): ?DocumentModel => $type === $doc->resourceType && $id === $doc->resourceId && $locale === $doc->locale
                ? $doc
                : null,
            canonicalUrlResolver: static fn (DocumentModel $d): string => 'https://qa.example.com/questions/' . $d->slug,
        );
    }

    public function testRendersDeterministicMarkdownWithFrontMatterDropsRawHtmlAndRestrictsSchemes(): void
    {
        $renderer = $this->renderer($this->sampleDocument());

        $first = $renderer->render('question', '42', 'en');
        $second = $renderer->render('question', '42', 'en');

        self::assertSame($first, $second, 'Markdown rendering must be deterministic for identical content.');

        // Front matter fields present.
        self::assertStringStartsWith("---\n", $first);
        self::assertStringContainsString('url: "https://qa.example.com/questions/rotate-db-credentials"', $first);
        self::assertStringContainsString("locale: en\n", $first);
        self::assertStringContainsString('updated: "2026-11-20T09:12:00Z"', $first);
        self::assertStringContainsString("author: Ada Example\n", $first);
        self::assertStringContainsString("license: CC-BY-4.0\n", $first);
        self::assertStringContainsString("status: published\n", $first);

        // Structured blocks rendered accurately.
        self::assertStringContainsString('## Accepted answer', $first);
        self::assertStringContainsString("1. Add new key\n2. Deploy\n3. Revoke old key", $first);
        self::assertStringContainsString("~~~~php\n", $first);
        self::assertStringContainsString("| Step | Downtime |\n| --- | --- |\n| Overlap | 0s |", $first);
        self::assertStringContainsString('[Safe docs](https://docs.example.com/keys)', $first);
        self::assertStringContainsString("## Sources\n\n- <https://docs.example.com/secretbox>\n- <mailto:security@example.com>", $first);

        // Security invariants: raw HTML dropped, unsafe schemes dropped, bidi control stripped.
        self::assertStringNotContainsString('<script>', $first);
        self::assertStringNotContainsString('<iframe', $first);
        self::assertStringNotContainsString('<b>', $first);
        self::assertStringNotContainsString('javascript:', $first);
        self::assertStringNotContainsString('data:text/html', $first);
        self::assertStringNotContainsString("\u{202E}", $first);
    }

    public function testMarkdownResponseCarriesNoindexCanonicalLinkEtagAndOptInVary(): void
    {
        $renderer = $this->renderer($this->sampleDocument());

        $direct = $renderer->toResponse(
            resourceType: 'question',
            resourceId: '42',
            locale: 'en',
            llmsTxtUrl: 'https://qa.example.com/llms.txt',
            negotiatedViaAccept: false,
        );

        self::assertSame(200, $direct->status);
        self::assertSame('text/markdown; charset=utf-8', $direct->headers['Content-Type']);
        self::assertSame('en', $direct->headers['Content-Language']);
        self::assertSame('noindex, follow', $direct->headers['X-Robots-Tag']);
        self::assertSame(
            '<https://qa.example.com/questions/rotate-db-credentials>; rel="canonical", <https://qa.example.com/llms.txt>; rel="describedby"',
            $direct->headers['Link']
        );
        self::assertArrayHasKey('ETag', $direct->headers);
        self::assertArrayNotHasKey('Vary', $direct->headers);

        $negotiated = $renderer->toResponse(
            resourceType: 'question',
            resourceId: '42',
            locale: 'en',
            llmsTxtUrl: 'https://qa.example.com/llms.txt',
            negotiatedViaAccept: true,
        );

        self::assertSame('Accept', $negotiated->headers['Vary']);
        self::assertSame($direct->headers['ETag'], $negotiated->headers['ETag']);
    }

    /**
     * @return iterable<string, array{Visibility}>
     */
    public static function nonPublicVisibilityProvider(): iterable
    {
        yield 'draft' => [Visibility::DRAFT];
        yield 'private' => [Visibility::PRIVATE];
        yield 'moderated' => [Visibility::MODERATED];
        yield 'deleted' => [Visibility::DELETED];
    }

    #[DataProvider('nonPublicVisibilityProvider')]
    public function testRefusesNonPublicDocumentsFailClosed(Visibility $visibility): void
    {
        $renderer = $this->renderer($this->sampleDocument($visibility));

        $this->expectException(InvalidArgumentException::class);
        $renderer->render('question', '42', 'en');
    }

    public function testLlmsTxtFollowsV2FormatAndVerifiesEveryLinkResolves(): void
    {
        $validUrls = [
            'https://qa.example.com/questions/rotate-db-credentials.md' => true,
            'https://qa.example.com/sitemap.xml' => true,
            'https://qa.example.com/feed/atom.xml' => true,
        ];

        $generator = new LlmsTxtGenerator(
            linkResolver: static fn (string $url): bool => isset($validUrls[$url]),
        );

        $response = $generator->toResponse(
            siteName: 'QuestionAnswer CMS',
            summary: 'Public Q&A knowledge base with Markdown representations for every published question.',
            sections: [
                'Featured Questions' => [
                    new LlmsTxtEntry(
                        'Rotate DB credentials',
                        'https://qa.example.com/questions/rotate-db-credentials.md',
                        'Zero-downtime rotation guide'
                    ),
                ],
                'Discovery' => [
                    new LlmsTxtEntry('Sitemap Index', 'https://qa.example.com/sitemap.xml'),
                ],
            ],
            optionalEntries: [
                new LlmsTxtEntry('Atom Feed', 'https://qa.example.com/feed/atom.xml'),
            ],
        );

        self::assertSame(200, $response->status);
        self::assertSame('text/markdown; charset=utf-8', $response->headers['Content-Type']);
        self::assertStringStartsWith("# QuestionAnswer CMS\n\n> Public Q&A knowledge base", $response->body);
        self::assertStringContainsString("## Featured Questions\n\n- [Rotate DB credentials](https://qa.example.com/questions/rotate-db-credentials.md): Zero-downtime rotation guide", $response->body);
        self::assertStringContainsString("## Optional\n\n- [Atom Feed](https://qa.example.com/feed/atom.xml)", $response->body);
    }

    public function testLlmsTxtRejectsBrokenOrUnsafeLinkFailClosed(): void
    {
        $generator = new LlmsTxtGenerator(
            linkResolver: static fn (string $url): bool => $url === 'https://qa.example.com/exists.md',
        );

        $this->expectException(InvalidArgumentException::class);
        $generator->render(
            siteName: 'QuestionAnswer CMS',
            summary: 'Summary',
            sections: [
                'Broken' => [
                    new LlmsTxtEntry('Missing', 'https://qa.example.com/does-not-exist.md'),
                ],
            ],
        );
    }

    public function testAppLayoutEmitsMarkdownAlternateAndDescribedbyLinks(): void
    {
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
            'title' => 'Rotate DB credentials',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://qa.example.com/questions/rotate-db-credentials',
            'markdownAlternateUrl' => 'https://qa.example.com/questions/rotate-db-credentials.md',
            'llmsTxtUrl' => 'https://qa.example.com/llms.txt',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [],
            'content' => SafeHtml::fromSanitized('<h1>Rotate DB credentials</h1>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString(
            '<link rel="alternate" type="text/markdown" href="https://qa.example.com/questions/rotate-db-credentials.md">',
            $html
        );
        self::assertStringContainsString(
            '<link rel="describedby" href="https://qa.example.com/llms.txt">',
            $html
        );
    }
}
