<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\ReadProjection;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies UI-007: RTL snapshots with logical CSS properties and swapped directional icons,
 * keyboard-only focusability invariants across every public page, and syntax validity of the
 * Playwright E2E test suite.
 */
final class RtlAndKeyboardNavigationTest extends TestCase
{
    private const MAX_COMBINED_CSS_BYTES = 20480;

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-rtl-' . bin2hex(random_bytes(8));

        foreach (['layouts', 'questions', 'search', 'navigation', 'errors'] as $sub) {
            mkdir($this->compiledDir . '/' . $sub, 0700, true);
        }
    }

    protected function tearDown(): void
    {
        $files = [
            'layouts/app.php',
            'questions/feed.php',
            'questions/detail.php',
            'questions/thread.php',
            'questions/composer.php',
            'search/index.php',
            'navigation/browse.php',
            'errors/offline.php',
        ];

        foreach ($files as $rel) {
            $path = $this->compiledDir . '/' . $rel;
            if (is_file($path)) {
                unlink($path);
            }
        }

        foreach (['layouts', 'questions', 'search', 'navigation', 'errors'] as $sub) {
            $dir = $this->compiledDir . '/' . $sub;
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function compileTemplate(string $relative): void
    {
        $source = file_get_contents($this->root() . '/resources/views/' . $relative);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/' . $relative, $compiler->compile($source));
    }

    public function testRtlDirectionalIconsCssMatchesPublicUsesLogicalPropertiesAndFitsBudget(): void
    {
        $sourceCss = file_get_contents($this->root() . '/resources/assets/css/rtl-icons.css');
        $publicCss = file_get_contents($this->root() . '/public/assets/rtl-icons.css');
        $appCss = file_get_contents($this->root() . '/public/assets/app.css');

        self::assertIsString($sourceCss);
        self::assertIsString($publicCss);
        self::assertIsString($appCss);
        self::assertSame($sourceCss, $publicCss);

        $sourceIcon = file_get_contents($this->root() . '/resources/assets/svg/arrow-forward.svg');
        $publicIcon = file_get_contents($this->root() . '/public/assets/arrow-forward.svg');
        self::assertIsString($sourceIcon);
        self::assertSame($sourceIcon, $publicIcon);

        // Directional icons swap in RTL; non-directional icons do not; code stays LTR.
        self::assertStringContainsString('[dir="rtl"] .qa-icon-directional', $publicCss);
        self::assertStringContainsString('transform: scaleX(-1);', $publicCss);
        self::assertStringContainsString('.qa-icon-nondirectional', $publicCss);
        self::assertStringContainsString('direction: ltr;', $publicCss);
        self::assertStringContainsString('unicode-bidi: isolate;', $publicCss);

        // Zero physical -left/-right properties in rtl-icons.css.
        self::assertDoesNotMatchRegularExpression('/\b(?:margin|padding|border|inset)-(?:left|right)\s*:/', $publicCss);

        // Combined compressed CSS stays within 20 KB budget.
        $compressed = gzencode($appCss . "\n" . $publicCss, 9);
        self::assertIsString($compressed);
        self::assertLessThanOrEqual(self::MAX_COMBINED_CSS_BYTES, strlen($compressed));
    }

    public function testEveryPublicPagePassesRtlSnapshotAndKeyboardNavigationInvariants(): void
    {
        $templates = [
            'layouts/app.php',
            'questions/feed.php',
            'questions/detail.php',
            'questions/thread.php',
            'questions/composer.php',
            'search/index.php',
            'navigation/browse.php',
            'errors/offline.php',
        ];

        foreach ($templates as $template) {
            $this->compileTemplate($template);
        }

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $projection = new ReadProjection(
            document: new DocumentModel(
                resourceType: 'question',
                resourceId: '42',
                locale: 'ar',
                slug: 'cache-ar',
                title: 'كيف يعمل التخزين المؤقت؟',
                blocks: [],
                visibility: Visibility::PUBLIC,
                revisionHash: 'abc123',
                updatedAt: '2026-12-10T12:00:00Z',
                authorName: 'سارة',
            ),
            publishedLocales: ['en', 'ar'],
        );

        $pages = [
            'feed' => $engine->render('questions/feed', [
                'heading' => 'الأسئلة',
                'emptyMessage' => 'لا توجد أسئلة.',
                'paginationLabel' => 'الصفحات',
                'nextPageLabel' => 'التالي',
                'endOfListLabel' => 'النهاية',
                'items' => [
                    [
                        'projection' => $projection,
                        'url' => '/ar/questions/42',
                        'excerpt' => 'شرح التخزين المؤقت.',
                        'answerCount' => 1,
                        'score' => 3,
                    ],
                ],
                'nextPageUrl' => '/ar/?cursor=2',
            ]),
            'detail-thread-composer' => $engine->render('questions/detail', [
                'projection' => $projection,
                'projectedHtml' => SafeHtml::fromSanitized('<p>تفاصيل السؤال.</p>'),
                'feedUrl' => '/ar/',
                'feedLabel' => 'العودة',
                'answerCount' => 1,
                'score' => 3,
                'topics' => ['php'],
            ]) . $engine->render('questions/thread', [
                'threadHeading' => 'النقاش',
                'nodes' => [
                    [
                        'id' => '42',
                        'type' => 'question',
                        'depth' => 0,
                        'authorName' => 'سارة',
                        'createdAt' => '2026-12-10',
                        'locale' => 'ar',
                        'bodyHtml' => SafeHtml::fromSanitized('<p>نص السؤال.</p>'),
                        'permalinkUrl' => '#node-42',
                        'replyUrl' => '/ar/questions/42/reply',
                        'replyLabel' => 'رد',
                        'continueThreadUrl' => null,
                        'continueThreadLabel' => null,
                        'childBranchId' => 'branch-42',
                        'hiddenRepliesLabel' => 'إخفاء',
                        'collapseLabel' => 'إخفاء الردود',
                        'status' => 'published',
                        'placeholderText' => null,
                        'accepted' => false,
                    ],
                ],
            ]) . $engine->render('questions/composer', [
                'heading' => 'أضف إجابة',
                'actionUrl' => '/ar/questions/42/answers',
                'csrfToken' => 'placeholder-csrf',
                'parentId' => '42',
                'nodeType' => 'answer',
                'bodyLabel' => 'إجابتك',
                'bodyHint' => 'نص عادي أو ماركداون.',
                'bodyValue' => '',
                'submitLabel' => 'نشر',
                'errors' => [],
            ]),
            'search-and-nav' => $engine->render('navigation/browse', [
                'navLabel' => 'تصفح',
                'links' => [
                    ['id' => 'topics', 'label' => 'المواضيع', 'href' => '/ar/topics', 'active' => false],
                    ['id' => 'recent', 'label' => 'الأحدث', 'href' => '/ar/recent', 'active' => true],
                    ['id' => 'unanswered', 'label' => 'بلا إجابة', 'href' => '/ar/unanswered', 'active' => false],
                ],
            ]) . $engine->render('search/index', [
                'heading' => 'بحث',
                'searchFormLabel' => 'بحث الموقع',
                'searchInputLabel' => 'كلمات البحث',
                'searchSubmitLabel' => 'ابحث',
                'searchActionUrl' => '/ar/search',
                'query' => 'php',
                'locale' => 'ar',
                'includeLocaleField' => true,
                'resultCountAnnouncement' => '1 نتيجة',
                'fallbackDisclosure' => null,
                'emptyMessage' => 'لا نتائج',
                'filtersLabel' => 'تصفية',
                'filterLinks' => [],
                'results' => [],
                'paginationLabel' => 'الصفحات',
                'nextPageLabel' => 'التالي',
                'endOfListLabel' => 'النهاية',
                'nextPageUrl' => null,
            ]),
            'offline' => $engine->render('errors/offline', [
                'heading' => 'أنت غير متصل',
                'message' => 'لا يوجد اتصال بالشبكة.',
                'retryLabel' => 'إعادة المحاولة',
                'retryUrl' => '/ar/',
            ]),
        ];

        foreach ($pages as $name => $bodyHtml) {
            $fullHtml = $engine->render('layouts/app', [
                'locale' => 'ar',
                'dir' => 'rtl',
                'theme' => 'system',
                'title' => 'صفحة — QuestionAnswer',
                'siteName' => 'QuestionAnswer',
                'stylesheetUrl' => '/assets/app.css',
                'skipLabel' => 'تخطي إلى المحتوى',
                'primaryNavLabel' => 'رئيسي',
                'mobileNavLabel' => 'محمول',
                'navItems' => [
                    ['label' => 'الأسئلة', 'href' => '/ar/', 'active' => true],
                ],
                'content' => SafeHtml::fromSanitized($bodyHtml),
                'footerText' => 'QuestionAnswer',
            ]);

            self::assertStringContainsString('<html lang="ar" dir="rtl"', $fullHtml, $name . ' must declare RTL');
            self::assertStringContainsString('<a class="qa-skip-link" href="#main-content">', $fullHtml, $name . ' must include skip link');
            self::assertStringContainsString('<main id="main-content" class="qa-main" tabindex="-1">', $fullHtml, $name . ' must include focusable main landmark');

            $dom = new \DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8" ?>' . $fullHtml);
            libxml_clear_errors();

            $xpath = new \DOMXPath($dom);

            // 1. Skip link is the very first focusable element in tab order.
            $firstFocusable = $xpath->query('(//a[@href]|//button|//input[not(@type="hidden")]|//textarea|//select)[1]');
            self::assertNotFalse($firstFocusable);
            self::assertSame(1, $firstFocusable->length);
            self::assertInstanceOf(\DOMElement::class, $firstFocusable->item(0));
            self::assertSame('qa-skip-link', $firstFocusable->item(0)->getAttribute('class'), $name . ' skip link must be first in tab order');

            // 2. Zero positive tabindex values.
            $positiveTab = $xpath->query('//*[@tabindex > 0]');
            self::assertNotFalse($positiveTab);
            self::assertSame(0, $positiveTab->length, $name . ' must not use positive tabindex');

            // 3. Zero focusable elements hidden from assistive tech with aria-hidden="true".
            $hiddenFocusable = $xpath->query('(//a[@href]|//button|//input[not(@type="hidden")]|//textarea|//select)[@aria-hidden="true"]');
            self::assertNotFalse($hiddenFocusable);
            self::assertSame(0, $hiddenFocusable->length, $name . ' must not aria-hide focusable controls');

            // 4. Every visible form control has an explicitly bound <label for="id">.
            $inputs = $xpath->query('//input[not(@type="hidden")]|//textarea|//select');
            self::assertNotFalse($inputs);
            foreach ($inputs as $control) {
                self::assertInstanceOf(\DOMElement::class, $control);
                $id = $control->getAttribute('id');
                self::assertNotSame('', $id, $name . ' form controls must have an id');
                $label = $xpath->query('//label[@for="' . $id . '"]');
                self::assertNotFalse($label);
                self::assertSame(1, $label->length, $name . ' control #' . $id . ' must have an explicit label');
            }
        }
    }

    public function testPlaywrightRtlAndKeyboardSpecExistsAndParsesCleanly(): void
    {
        $specPath = $this->root() . '/tests/E2E/rtl-and-keyboard.spec.mjs';
        $configPath = $this->root() . '/tests/E2E/playwright.config.mjs';

        self::assertFileExists($specPath);
        self::assertFileExists($configPath);

        $spec = file_get_contents($specPath);
        self::assertIsString($spec);
        self::assertStringContainsString('qa-icon-directional', $spec);
        self::assertStringContainsString("keyboard.press('Tab')", $spec);
        self::assertStringContainsString("dir: 'rtl'", $spec);

        $nodeBinary = PHP_OS_FAMILY === 'Windows' ? 'where node' : 'command -v node';
        $whichOut = [];
        $whichCode = 1;
        exec($nodeBinary . ' 2>&1', $whichOut, $whichCode);

        if ($whichCode !== 0) {
            return;
        }

        foreach ([$specPath, $configPath] as $file) {
            $out = [];
            $code = 1;
            exec('node --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
            self::assertSame(0, $code, implode("\n", $out));
        }
    }
}
