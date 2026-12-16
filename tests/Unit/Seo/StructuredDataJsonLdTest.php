<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Contracts\Seo\StructuredData;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Seo\BreadcrumbItem;
use QuestionAnswer\Modules\Seo\StructuredAnswer;
use QuestionAnswer\Modules\Seo\StructuredComment;
use QuestionAnswer\Modules\Seo\StructuredDataGraphBuilder;
use QuestionAnswer\Modules\Seo\StructuredQuestion;

/**
 * Verifies SEO-003 (ADR 0002 D6): valid QAPage JSON-LD graph with Question, Answer,
 * Comment, author, dates, upvote counts, BreadcrumbList, strict public-only visibility
 * filtering (SEC-D-04), and script-element breakout immunity in rendered HTML.
 */
final class StructuredDataJsonLdTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-seo-003-' . bin2hex(random_bytes(8));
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

    private function sampleQuestion(Visibility $visibility = Visibility::PUBLIC): StructuredQuestion
    {
        return new StructuredQuestion(
            id: '42',
            locale: 'en',
            canonicalUrl: 'https://qa.example.com/questions/rotate-db-credentials',
            title: 'How do I rotate <b>DB</b> &amp; cache credentials?',
            bodyText: 'We need zero-downtime rotation on shared hosting.',
            authorName: 'Ada Example',
            createdAt: '2026-11-18T08:00:00Z',
            updatedAt: '2026-11-20T09:12:00Z',
            upvoteCount: 19,
            visibility: $visibility,
            answers: [
                new StructuredAnswer(
                    id: '101',
                    text: 'Use dual-key overlap in SecretBox before revoking the old key.',
                    authorName: 'Bo Maintainer',
                    createdAt: '2026-11-18T10:00:00Z',
                    updatedAt: '2026-11-19T11:00:00Z',
                    upvoteCount: 14,
                    accepted: true,
                    visibility: Visibility::PUBLIC,
                    authorUrl: 'https://qa.example.com/users/bo',
                    comments: [
                        new StructuredComment(
                            id: '201',
                            text: 'Confirmed on MariaDB 10.11.',
                            authorName: 'Caro',
                            createdAt: '2026-11-18T12:00:00Z',
                            visibility: Visibility::PUBLIC,
                        ),
                        new StructuredComment(
                            id: '202',
                            text: 'Hidden moderation note',
                            authorName: 'Mod',
                            createdAt: '2026-11-18T13:00:00Z',
                            visibility: Visibility::MODERATED,
                        ),
                    ],
                ),
                new StructuredAnswer(
                    id: '102',
                    text: 'Alternative: rotate during a brief maintenance window.',
                    authorName: 'Dan',
                    createdAt: '2026-11-19T08:00:00Z',
                    updatedAt: null,
                    upvoteCount: 3,
                    accepted: false,
                    visibility: Visibility::PUBLIC,
                ),
                new StructuredAnswer(
                    id: '103',
                    text: 'Secret draft answer that must never leak.',
                    authorName: 'Eve',
                    createdAt: '2026-11-19T09:00:00Z',
                    updatedAt: null,
                    upvoteCount: 0,
                    accepted: false,
                    visibility: Visibility::DRAFT,
                ),
            ],
            comments: [
                new StructuredComment(
                    id: '301',
                    text: 'Clarification: shared hosting without root.',
                    authorName: 'Ada Example',
                    createdAt: '2026-11-18T08:30:00Z',
                    visibility: Visibility::PUBLIC,
                ),
            ],
            breadcrumbs: [
                new BreadcrumbItem('Home', 'https://qa.example.com/'),
                new BreadcrumbItem('Questions', 'https://qa.example.com/questions'),
                new BreadcrumbItem('How do I rotate DB & cache credentials?', 'https://qa.example.com/questions/rotate-db-credentials'),
            ],
            authorUrl: 'https://qa.example.com/users/ada',
            siteUrl: 'https://qa.example.com',
        );
    }

    public function testBuildsValidQaPageAndBreadcrumbListMatchingVisiblePublicContent(): void
    {
        $question = $this->sampleQuestion();
        $builder = new StructuredDataGraphBuilder(
            availableLocales: ['en', 'de'],
            questionLoader: static fn (string $id, string $locale): ?StructuredQuestion => $id === '42' && $locale === 'en' ? $question : null,
        );

        $graph = $builder->graph(StructuredData::TYPE_QUESTION, '42', 'en');

        self::assertSame('https://schema.org', $graph['@context']);
        self::assertIsArray($graph['@graph']);
        self::assertCount(2, $graph['@graph']);

        $qaPage = $graph['@graph'][0];
        self::assertSame('QAPage', $qaPage['@type']);
        self::assertSame('https://qa.example.com/questions/rotate-db-credentials#qapage', $qaPage['@id']);
        self::assertSame('en', $qaPage['inLanguage']);
        self::assertSame(['@id' => 'https://qa.example.com#website'], $qaPage['isPartOf']);

        $main = $qaPage['mainEntity'];
        self::assertSame('Question', $main['@type']);
        self::assertSame('https://qa.example.com/questions/rotate-db-credentials#question', $main['@id']);
        // Plain text: HTML stripped and entities decoded, never pre-escaped.
        self::assertSame('How do I rotate DB & cache credentials?', $main['name']);
        self::assertSame('We need zero-downtime rotation on shared hosting.', $main['text']);
        self::assertSame('2026-11-18T08:00:00Z', $main['dateCreated']);
        self::assertSame('2026-11-20T09:12:00Z', $main['dateModified']);
        self::assertSame(19, $main['upvoteCount']);
        // Only the 2 public answers are counted (draft answer #103 is excluded).
        self::assertSame(2, $main['answerCount']);
        self::assertSame(['@type' => 'Person', 'name' => 'Ada Example', 'url' => 'https://qa.example.com/users/ada'], $main['author']);

        // Accepted answer and its public comment only (moderated comment #202 excluded).
        self::assertSame('Answer', $main['acceptedAnswer']['@type']);
        self::assertSame('https://qa.example.com/questions/rotate-db-credentials#answer-101', $main['acceptedAnswer']['@id']);
        self::assertSame(14, $main['acceptedAnswer']['upvoteCount']);
        self::assertSame('Bo Maintainer', $main['acceptedAnswer']['author']['name']);
        self::assertCount(1, $main['acceptedAnswer']['comment']);
        self::assertSame('Confirmed on MariaDB 10.11.', $main['acceptedAnswer']['comment'][0]['text']);

        // Suggested answer excludes draft answer #103.
        self::assertCount(1, $main['suggestedAnswer']);
        self::assertSame('https://qa.example.com/questions/rotate-db-credentials#answer-102', $main['suggestedAnswer'][0]['@id']);
        self::assertSame(3, $main['suggestedAnswer'][0]['upvoteCount']);
        self::assertArrayNotHasKey('dateModified', $main['suggestedAnswer'][0]);

        // BreadcrumbList matches visible breadcrumbs with 1-based positions.
        $breadcrumbs = $graph['@graph'][1];
        self::assertSame('BreadcrumbList', $breadcrumbs['@type']);
        self::assertSame('https://qa.example.com/questions/rotate-db-credentials#breadcrumb', $breadcrumbs['@id']);
        self::assertCount(3, $breadcrumbs['itemListElement']);
        self::assertSame(1, $breadcrumbs['itemListElement'][0]['position']);
        self::assertSame('Home', $breadcrumbs['itemListElement'][0]['name']);
        self::assertSame(3, $breadcrumbs['itemListElement'][2]['position']);

        // Ensure neither FAQPage nor aggregateRating is invented.
        $serialized = json_encode($graph, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('FAQPage', $serialized);
        self::assertStringNotContainsString('aggregateRating', $serialized);
        self::assertStringNotContainsString('Secret draft answer', $serialized);
        self::assertStringNotContainsString('Hidden moderation note', $serialized);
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
    public function testNonPublicQuestionIsRefusedFailClosed(Visibility $visibility): void
    {
        $question = $this->sampleQuestion($visibility);
        $builder = new StructuredDataGraphBuilder(
            availableLocales: ['en'],
            questionLoader: static fn (string $id, string $locale): StructuredQuestion => $question,
        );

        $this->expectException(InvalidArgumentException::class);
        $builder->graph(StructuredData::TYPE_QUESTION, '42', 'en');
    }

    public function testUnknownResourceTypeOrUnservedLocaleThrows(): void
    {
        $question = $this->sampleQuestion();
        $builder = new StructuredDataGraphBuilder(
            availableLocales: ['en'],
            questionLoader: static fn (string $id, string $locale): StructuredQuestion => $question,
        );

        $this->expectException(InvalidArgumentException::class);
        $builder->graph(StructuredData::TYPE_QUESTION, '42', 'fr');
    }

    public function testRenderedScriptElementParsesAsJsonAndPreventsScriptBreakout(): void
    {
        $payload = 'Breakout </script><script>alert("xss")</script> & <!-- comment -->';

        $hostileQuestion = new StructuredQuestion(
            id: '99',
            locale: 'en',
            canonicalUrl: 'https://qa.example.com/questions/breakout-test',
            title: $payload,
            bodyText: 'Body with </script> and </SCRIPT> closing tags.',
            authorName: 'Attacker </script>',
            createdAt: '2026-12-01T00:00:00Z',
            updatedAt: null,
            upvoteCount: 0,
            visibility: Visibility::PUBLIC,
            breadcrumbs: [
                new BreadcrumbItem('Home', 'https://qa.example.com/'),
                new BreadcrumbItem($payload, 'https://qa.example.com/questions/breakout-test'),
            ],
        );

        $builder = new StructuredDataGraphBuilder(
            availableLocales: ['en'],
            questionLoader: static fn (string $id, string $locale): StructuredQuestion => $hostileQuestion,
        );

        $graph = $builder->graph(StructuredData::TYPE_QUESTION, '99', 'en');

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
            'title' => 'Breakout test',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://qa.example.com/questions/breakout-test',
            'jsonLdGraph' => $graph,
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [],
            'content' => SafeHtml::fromSanitized('<h1>Breakout test</h1>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        // Exactly one <script> and one </script> in the entire rendered document: zero breakout.
        self::assertSame(1, substr_count(strtolower($html), '<script'));
        self::assertSame(1, substr_count(strtolower($html), '</script>'));

        $matched = preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
        self::assertSame(1, $matched);

        $decoded = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('https://schema.org', $decoded['@context']);
        self::assertSame('QAPage', $decoded['@graph'][0]['@type']);
        self::assertSame('BreadcrumbList', $decoded['@graph'][1]['@type']);

        // Also prove the encoding boundary itself escapes raw </script> tags with hex flags.
        $rawEncoded = (new ContextualEscaper())->jsonLd(['text' => '</script><script>alert(1)</script>']);
        self::assertStringNotContainsString('</script', strtolower($rawEncoded));
        self::assertStringContainsString('\u003C', $rawEncoded);
        self::assertStringContainsString('\u003E', $rawEncoded);
    }
}
