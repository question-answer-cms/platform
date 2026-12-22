<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\I18n;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\ReadProjection;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Automated tests for I18N-011 (T158):
 * - 40% pseudo-localization expansion with placeholder preservation across every default message
 * - 100% default-locale completeness enforcement (including fail-closed negative tests)
 * - RTL HTML layout snapshot and logical CSS verification
 * - Hreflang reciprocity validation (positive and fail-closed negative tests)
 */
final class PseudoLocalizationAndCompletenessGateTest extends TestCase
{
    public function testCliGateSelfTestAndRepositoryCataloguesPassAt100PercentCompleteness(): void
    {
        [$selfExit, $selfOut] = $this->runI18nCli(['--self-test']);
        self::assertSame(0, $selfExit, $selfOut);
        self::assertStringContainsString('self-test passed', $selfOut);

        [$repoExit, $repoOut] = $this->runI18nCli([]);
        self::assertSame(0, $repoExit, $repoOut);
        self::assertStringContainsString('default completeness 100.0%', $repoOut);
        self::assertStringContainsString('pseudo-localization >=40% expansion passed', $repoOut);
        self::assertStringContainsString('hreflang reciprocity passed', $repoOut);
    }

    public function testCompletenessGateFailsClosedOnEmptyDefaultOrOrphanedSecondaryKey(): void
    {
        $tmpDir = sys_get_temp_dir() . '/qa-i18n-011-neg-' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/en', 0755, true);
        mkdir($tmpDir . '/de', 0755, true);

        file_put_contents($tmpDir . '/manifest.php', "<?php\nreturn ['en' => ['default']];\n");
        file_put_contents($tmpDir . '/en/default.php', "<?php\nreturn ['nav.ok' => 'Questions', 'nav.empty' => '   '];\n");

        [$emptyExit, $emptyOut] = $this->runI18nCli(['--lang-dir=' . $tmpDir]);
        self::assertNotSame(0, $emptyExit);
        self::assertStringContainsString('is empty', $emptyOut);

        // Fix default, add orphaned key in secondary locale
        file_put_contents($tmpDir . '/en/default.php', "<?php\nreturn ['nav.ok' => 'Questions'];\n");
        file_put_contents($tmpDir . '/de/default.php', "<?php\nreturn ['nav.ok' => 'Fragen', 'nav.orphan' => 'Verwaist'];\n");

        [$orphanExit, $orphanOut] = $this->runI18nCli(['--lang-dir=' . $tmpDir]);
        self::assertNotSame(0, $orphanExit);
        self::assertStringContainsString('orphaned key', $orphanOut);

        @unlink($tmpDir . '/en/default.php');
        @unlink($tmpDir . '/de/default.php');
        @unlink($tmpDir . '/manifest.php');
        @rmdir($tmpDir . '/en');
        @rmdir($tmpDir . '/de');
        @rmdir($tmpDir);
    }

    public function testHreflangReciprocityFailsClosedOnAsymmetricOrMissingSelfLink(): void
    {
        $tmpJson = sys_get_temp_dir() . '/qa-i18n-011-hreflang-' . bin2hex(random_bytes(4)) . '.json';

        $asymmetric = [
            'en' => [
                'url' => 'https://example.test/en/questions/1',
                'alternates' => [
                    'en' => 'https://example.test/en/questions/1',
                    'de' => 'https://example.test/de/questions/1',
                ],
            ],
            'de' => [
                'url' => 'https://example.test/de/questions/1',
                'alternates' => [
                    'de' => 'https://example.test/de/questions/1',
                ],
            ],
        ];
        file_put_contents($tmpJson, json_encode($asymmetric, JSON_THROW_ON_ERROR));

        [$asymExit, $asymOut] = $this->runI18nCli(['--hreflang-json=' . $tmpJson]);
        self::assertNotSame(0, $asymExit);
        self::assertStringContainsString('Non-reciprocal hreflang', $asymOut);

        $missingSelf = [
            'en' => [
                'url' => 'https://example.test/en/questions/1',
                'alternates' => [],
            ],
        ];
        file_put_contents($tmpJson, json_encode($missingSelf, JSON_THROW_ON_ERROR));

        [$selfExit, $selfOut] = $this->runI18nCli(['--hreflang-json=' . $tmpJson]);
        self::assertNotSame(0, $selfExit);
        self::assertStringContainsString('missing a self-referencing hreflang', $selfOut);

        @unlink($tmpJson);
    }

    public function testRtlLayoutSnapshotAndLogicalCssSupport(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $compiledDir = sys_get_temp_dir() . '/qa-i18n-011-rtl-' . bin2hex(random_bytes(4));
        mkdir($compiledDir . '/layouts', 0755, true);
        mkdir($compiledDir . '/questions', 0755, true);

        $compiler = new TemplateCompiler();
        file_put_contents(
            $compiledDir . '/layouts/app.php',
            $compiler->compile((string) file_get_contents($repoRoot . '/resources/views/layouts/app.php')),
        );
        file_put_contents(
            $compiledDir . '/questions/feed.php',
            $compiler->compile((string) file_get_contents($repoRoot . '/resources/views/questions/feed.php')),
        );

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $compiledDir);

        $projection = new ReadProjection(
            document: new DocumentModel(
                resourceType: 'question',
                resourceId: 'q-rtl-1',
                locale: 'ar',
                slug: 'rtl-snapshot-question',
                title: 'كيف يعمل نظام الأسئلة والأجوبة؟',
                blocks: [new ContentBlock('paragraph', ['text' => 'محتوى عربي لاختبار اتجاه النص من اليمين إلى اليسار.'])],
                visibility: Visibility::PUBLIC,
                revisionHash: 'rev-rtl-1',
                updatedAt: '2026-12-22T00:00:00Z',
                authorName: 'ليلى',
                sources: [],
            ),
            publishedLocales: ['en', 'ar'],
        );

        $feedHtml = $engine->render('questions/feed', [
            'heading' => '[Ŕéçéñţ ǫúéšţíóñš ~~~~~]',
            'emptyMessage' => '[Ñó ǫúéšţíóñš ýéţ. ~~~~~]',
            'paginationLabel' => '[Ǫúéšţíóñ þáğíñáţíóñ ~~~~~~]',
            'nextPageLabel' => '[Ñéẋţ þáğé ~~~]',
            'endOfListLabel' => '[Éñđ óƒ ļíšţ. ~~~~]',
            'items' => [
                [
                    'projection' => $projection,
                    'url' => '/ar/questions/rtl-snapshot-question',
                    'excerpt' => 'محتوى عربي لاختبار اتجاه النص.',
                    'answerCount' => 3,
                    'score' => 9,
                ],
            ],
            'nextPageUrl' => null,
        ]);

        $pageHtml = $engine->render('layouts/app', [
            'locale' => 'ar',
            'dir' => 'rtl',
            'theme' => 'system',
            'title' => 'الأسئلة — QuestionAnswer',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://example.test/ar/questions',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'تخطي إلى المحتوى الرئيسي',
            'primaryNavLabel' => 'التنقل الرئيسي',
            'mobileNavLabel' => 'التنقل للجوال',
            'navItems' => [
                ['label' => 'الأسئلة', 'href' => '/ar/questions', 'active' => true],
            ],
            'content' => SafeHtml::fromSanitized($feedHtml),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString('lang="ar"', $pageHtml);
        self::assertStringContainsString('dir="rtl"', $pageHtml);
        self::assertStringContainsString('كيف يعمل نظام الأسئلة والأجوبة؟', $pageHtml);
        self::assertStringContainsString('href="https://example.test/ar/questions"', $pageHtml);

        $css = (string) file_get_contents($repoRoot . '/public/assets/app.css');
        self::assertStringContainsString('inline', $css, 'Stylesheet must use CSS logical properties for RTL support.');

        @unlink($compiledDir . '/layouts/app.php');
        @unlink($compiledDir . '/questions/feed.php');
        @rmdir($compiledDir . '/layouts');
        @rmdir($compiledDir . '/questions');
        @rmdir($compiledDir);
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string}
     */
    private function runI18nCli(array $args): array
    {
        $script = dirname(__DIR__, 3) . '/tools/validate_i18n.php';
        $parts = [escapeshellarg(PHP_BINARY), escapeshellarg($script)];

        foreach ($args as $arg) {
            $parts[] = escapeshellarg($arg);
        }

        $output = [];
        $exitCode = 0;
        exec(implode(' ', $parts) . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
