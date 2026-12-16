<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies the UI-001 design tokens, logical CSS invariant, 20 KB compressed CSS budget,
 * and server-rendered mobile-first app shell snapshot.
 */
final class DesignSystemAndAppShellTest extends TestCase
{
    private const MAX_COMPRESSED_CSS_BYTES = 20480;

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-shell-' . bin2hex(random_bytes(8));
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

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function css(): string
    {
        $source = file_get_contents($this->root() . '/resources/assets/css/app.css');
        self::assertIsString($source);

        return $source;
    }

    public function testPublicStylesheetMatchesSourceStylesheet(): void
    {
        $public = file_get_contents($this->root() . '/public/assets/app.css');

        self::assertSame($this->css(), $public);
    }

    public function testInitialCssStaysWithinTwentyKilobyteCompressedBudget(): void
    {
        $compressed = gzencode($this->css(), 9);
        self::assertIsString($compressed);

        $bytes = strlen($compressed);

        self::assertGreaterThan(0, $bytes);
        self::assertLessThanOrEqual(
            self::MAX_COMPRESSED_CSS_BYTES,
            $bytes,
            sprintf('Compressed app.css is %d bytes, exceeding the 20 KB budget.', $bytes)
        );
    }

    public function testDesignTokensCoverAllRequiredGroupsAndThemes(): void
    {
        $css = $this->css();

        $requiredTokens = [
            '--qa-color-bg:',
            '--qa-color-surface:',
            '--qa-color-surface-raised:',
            '--qa-color-text:',
            '--qa-color-text-muted:',
            '--qa-color-border:',
            '--qa-color-brand:',
            '--qa-color-brand-contrast:',
            '--qa-color-success:',
            '--qa-color-warning:',
            '--qa-color-danger:',
            '--qa-color-focus:',
            '--qa-space-0:',
            '--qa-space-4:',
            '--qa-space-8:',
            '--qa-font-sans:',
            '--qa-font-mono:',
            '--qa-text-base:',
            '--qa-leading-normal:',
            '--qa-radius-sm:',
            '--qa-radius-md:',
            '--qa-radius-lg:',
            '--qa-radius-pill:',
            '--qa-motion-fast:',
            '--qa-ease-standard:',
            '--qa-layer-sticky:',
            '--qa-focus-width:',
            '--qa-thread-indent:',
            'color-scheme: light dark;',
            ':root[data-theme="light"]',
            ':root[data-theme="dark"]',
            '@media (prefers-color-scheme: dark)',
            '@media (prefers-reduced-motion: reduce)',
            '@media (forced-colors: active)',
        ];

        foreach ($requiredTokens as $token) {
            self::assertStringContainsString($token, $css, sprintf('Missing required token or rule: %s', $token));
        }
    }

    public function testStylesheetUsesLogicalCssPropertiesOnly(): void
    {
        $css = $this->css();
        $withoutComments = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;

        $forbiddenPhysical = [
            '/\bmargin-(?:left|right|top|bottom)\s*:/i',
            '/\bpadding-(?:left|right|top|bottom)\s*:/i',
            '/\bborder-(?:left|right|top|bottom)(?:-[a-z]+)?\s*:/i',
            '/(?<![a-z-])(?:left|right|top|bottom)\s*:/i',
            '/\btext-align\s*:\s*(?:left|right)\b/i',
        ];

        foreach ($forbiddenPhysical as $pattern) {
            self::assertSame(
                0,
                preg_match($pattern, $withoutComments),
                sprintf('Physical CSS property matched %s; use logical properties instead.', $pattern)
            );
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function themeAndDirectionMatrix(): iterable
    {
        yield 'english light theme' => ['en', 'ltr', 'light'];
        yield 'english dark theme' => ['en', 'ltr', 'dark'];
        yield 'english system theme' => ['en', 'ltr', 'system'];
        yield 'arabic rtl system theme' => ['ar', 'rtl', 'system'];
    }

    #[DataProvider('themeAndDirectionMatrix')]
    public function testAppShellCompilesAndRendersValidSnapshotWithoutInlineScriptsOrStyles(
        string $locale,
        string $dir,
        string $theme,
    ): void {
        $templatePath = $this->root() . '/resources/views/layouts/app.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        $compiled = $compiler->compile($source);
        file_put_contents($this->compiledDir . '/layouts/app.php', $compiled);

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('layouts/app', [
            'locale' => $locale,
            'dir' => $dir,
            'theme' => $theme,
            'title' => 'Questions <script>alert(1)</script> — QuestionAnswer',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://example.com/questions',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [
                ['label' => 'Questions', 'href' => '/questions', 'active' => true],
                ['label' => 'Topics', 'href' => '/topics', 'active' => false],
                ['label' => 'Search', 'href' => '/search', 'active' => false],
            ],
            'content' => SafeHtml::fromSanitized('<h1>Recent questions</h1>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString(
            sprintf('<html lang="%s" dir="%s" data-theme="%s">', $locale, $dir, $theme),
            $html
        );
        self::assertStringContainsString('<meta name="color-scheme" content="light dark">', $html);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/questions">', $html);
        self::assertStringContainsString('<link rel="stylesheet" href="/assets/app.css">', $html);
        self::assertStringContainsString('<a class="qa-skip-link" href="#main-content">Skip to content</a>', $html);
        self::assertStringContainsString('<aside class="qa-sidebar">', $html);
        self::assertStringContainsString('<nav class="qa-bottom-nav" aria-label="Mobile navigation">', $html);
        self::assertStringContainsString('<main id="main-content" class="qa-main" tabindex="-1">', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringContainsString('<h1>Recent questions</h1>', $html);

        // Negative security assertions: escaped title & zero inline style/script tags (SEC-C-03).
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<style>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }
}
