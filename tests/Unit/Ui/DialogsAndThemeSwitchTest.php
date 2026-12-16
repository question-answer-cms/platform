<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies UI-005: native <dialog> modals and bottom sheets with accessible naming,
 * Esc/light-dismiss support, reduced-motion & scroll containment CSS, zero-reload
 * theme switching without altering cached HTML, and WCAG/axe-equivalent fixture checks.
 */
final class DialogsAndThemeSwitchTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-dialog-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/components', 0700, true);
        mkdir($this->compiledDir . '/layouts', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['components/dialog.php', 'components/theme-switch.php', 'layouts/app.php'] as $rel) {
            $path = $this->compiledDir . '/' . $rel;
            if (is_file($path)) {
                unlink($path);
            }
        }

        foreach ([$this->compiledDir . '/components', $this->compiledDir . '/layouts', $this->compiledDir] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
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

    public function testModalAndBottomSheetRenderNativeDialogWithoutRedundantAriaAndPassA11yInvariants(): void
    {
        $this->compileTemplate('layouts/app.php');
        $this->compileTemplate('components/dialog.php');
        $this->compileTemplate('components/theme-switch.php');

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $modal = $engine->render('components/dialog', [
            'dialogId' => 'confirm-delete',
            'title' => 'Delete <script>alert(1)</script> question?',
            'variant' => 'modal',
            'closedBy' => 'closerequest',
            'bodyHtml' => SafeHtml::fromSanitized('<p>This action is audited and reversible by moderators.</p>'),
            'cancelLabel' => 'Cancel',
            'confirmLabel' => 'Delete',
            'confirmValue' => 'delete',
            'destructive' => true,
        ]);

        $sheet = $engine->render('components/dialog', [
            'dialogId' => 'mobile-actions',
            'title' => 'Question actions',
            'variant' => 'sheet',
            'closedBy' => 'any',
            'bodyHtml' => SafeHtml::fromSanitized('<p>Share or cite this question.</p>'),
            'cancelLabel' => 'Close',
            'confirmLabel' => null,
            'confirmValue' => null,
            'destructive' => false,
        ]);

        $themeSwitch = $engine->render('components/theme-switch', [
            'groupLabel' => 'Color theme',
            'systemLabel' => 'System',
            'lightLabel' => 'Light',
            'darkLabel' => 'Dark',
        ]);

        $page = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'Dialog Fixture — QuestionAnswer',
            'siteName' => 'QuestionAnswer',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to main content',
            'primaryNavLabel' => 'Primary',
            'mobileNavLabel' => 'Mobile',
            'navItems' => [
                ['label' => 'Questions', 'href' => '/', 'active' => true],
            ],
            'content' => SafeHtml::fromSanitized($themeSwitch . $modal . $sheet),
            'footerText' => 'QuestionAnswer',
        ]);

        // Native <dialog> semantics without redundant role="dialog" or aria-modal.
        self::assertStringContainsString('<dialog id="confirm-delete" class="qa-dialog" aria-labelledby="confirm-delete-title" closedby="closerequest">', $page);
        self::assertStringContainsString('<dialog id="mobile-actions" class="qa-dialog qa-dialog-sheet" aria-labelledby="mobile-actions-title" closedby="any">', $page);
        self::assertStringNotContainsString('role="dialog"', $page);
        self::assertStringNotContainsString('aria-modal', $page);

        // Safe Cancel button gets autofocus on destructive confirmations; XSS is escaped.
        self::assertStringContainsString('class="qa-button qa-button-secondary" value="cancel" autofocus>Cancel</button>', $page);
        self::assertStringContainsString('class="qa-button qa-button-danger" value="delete">Delete</button>', $page);
        self::assertStringNotContainsString('<script>alert(1)</script>', $page);
        self::assertStringNotContainsString('<script', $page);

        // Cached HTML keeps neutral system theme and light-dark color-scheme.
        self::assertStringContainsString('data-theme="system"', $page);
        self::assertStringContainsString('<meta name="color-scheme" content="light dark">', $page);

        // Automated DOM/WCAG fixture audit (axe-equivalent structural checks).
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($page);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);

        // Every <dialog> has aria-labelledby pointing to an existing heading ID.
        $dialogs = $xpath->query('//dialog');
        self::assertNotFalse($dialogs);
        self::assertSame(2, $dialogs->length);

        foreach ($dialogs as $dialog) {
            self::assertInstanceOf(\DOMElement::class, $dialog);
            $labelledBy = $dialog->getAttribute('aria-labelledby');
            self::assertNotSame('', $labelledBy);
            $target = $xpath->query('//*[@id="' . $labelledBy . '"]');
            self::assertNotFalse($target);
            self::assertSame(1, $target->length, 'aria-labelledby must reference one existing element');
        }

        // Every <button> has an accessible name (text content or aria-label).
        $buttons = $xpath->query('//button');
        self::assertNotFalse($buttons);
        self::assertGreaterThan(0, $buttons->length);

        foreach ($buttons as $button) {
            self::assertInstanceOf(\DOMElement::class, $button);
            $name = trim($button->getAttribute('aria-label') !== '' ? $button->getAttribute('aria-label') : $button->textContent);
            self::assertNotSame('', $name, 'Every button must have an accessible name');
        }

        // Zero positive tabindex values anywhere in the document.
        $positiveTabindex = $xpath->query('//*[@tabindex > 0]');
        self::assertNotFalse($positiveTabindex);
        self::assertSame(0, $positiveTabindex->length);
    }

    public function testDialogCssHasScrollContainmentAndReducedMotionWithoutPhysicalProperties(): void
    {
        $css = file_get_contents($this->root() . '/public/assets/app.css');
        self::assertIsString($css);

        self::assertStringContainsString('dialog:modal', $css);
        self::assertStringContainsString('dialog::backdrop', $css);
        self::assertStringContainsString('overscroll-behavior: contain;', $css);
        self::assertStringContainsString('.qa-dialog-sheet', $css);
        self::assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
    }

    public function testDialogAndThemeScriptMatchesSourceAndAppliesThemeWithoutReload(): void
    {
        $sourcePath = $this->root() . '/resources/assets/js/dialog-and-theme.js';
        $publicPath = $this->root() . '/public/assets/dialog-and-theme.js';

        $source = file_get_contents($sourcePath);
        $public = file_get_contents($publicPath);
        self::assertIsString($source);
        self::assertSame($source, $public);

        $nodeBinary = PHP_OS_FAMILY === 'Windows' ? 'where node' : 'command -v node';
        $whichOut = [];
        $whichCode = 1;
        exec($nodeBinary . ' 2>&1', $whichOut, $whichCode);

        if ($whichCode !== 0) {
            return;
        }

        $script = <<<'JS'
const assert = require('assert');
const ui = require(process.argv[2]);

// Invalid themes fall back safely to system.
assert.strictEqual(ui.normalizeTheme('dark'), 'dark');
assert.strictEqual(ui.normalizeTheme('light'), 'light');
assert.strictEqual(ui.normalizeTheme('system'), 'system');
assert.strictEqual(ui.normalizeTheme('neon-evil'), 'system');
assert.strictEqual(ui.colorSchemeForTheme('system'), 'light dark');
assert.strictEqual(ui.colorSchemeForTheme('dark'), 'dark');
assert.strictEqual(ui.colorSchemeForTheme('light'), 'light');

// Theme switching updates data-theme, meta[name="color-scheme"], aria-pressed, and localStorage without reload.
const storeData = new Map();
const storage = {
  getItem: (k) => (storeData.has(k) ? storeData.get(k) : null),
  setItem: (k, v) => { storeData.set(k, v); },
  removeItem: (k) => { storeData.delete(k); },
};

const htmlAttrs = { 'data-theme': 'system' };
const metaAttrs = { content: 'light dark' };
const buttons = ['system', 'light', 'dark'].map((choice) => {
  const attrs = { 'data-theme-choice': choice, 'aria-pressed': choice === 'system' ? 'true' : 'false' };
  const listeners = {};
  return {
    getAttribute: (k) => attrs[k] ?? null,
    setAttribute: (k, v) => { attrs[k] = v; },
    addEventListener: (ev, fn) => { listeners[ev] = fn; },
    click: () => { if (listeners.click) listeners.click(); },
    attrs,
  };
});

const doc = {
  documentElement: { setAttribute: (k, v) => { htmlAttrs[k] = v; } },
  querySelector: (sel) => sel.includes('color-scheme') ? { setAttribute: (k, v) => { metaAttrs[k] = v; } } : null,
  querySelectorAll: (sel) => sel === '[data-theme-choice]' ? buttons : [],
};

ui.initDialogsAndThemes(doc, null, storage);

// Click Dark -> applies immediately without reload and persists.
buttons[2].click();
assert.strictEqual(htmlAttrs['data-theme'], 'dark');
assert.strictEqual(metaAttrs.content, 'dark');
assert.strictEqual(buttons[2].attrs['aria-pressed'], 'true');
assert.strictEqual(buttons[0].attrs['aria-pressed'], 'false');
assert.strictEqual(storeData.get(ui.THEME_STORAGE_KEY), 'dark');

// Click System -> reverts to light dark and removes localStorage override.
buttons[0].click();
assert.strictEqual(htmlAttrs['data-theme'], 'system');
assert.strictEqual(metaAttrs.content, 'light dark');
assert.strictEqual(storeData.has(ui.THEME_STORAGE_KEY), false);

// Blocked storage degrades gracefully without throwing.
const brokenStorage = {
  getItem: () => { throw new Error('blocked'); },
  setItem: () => { throw new Error('blocked'); },
  removeItem: () => { throw new Error('blocked'); },
};
assert.strictEqual(ui.readStoredTheme(brokenStorage), 'system');
assert.strictEqual(ui.persistTheme('dark', brokenStorage), 'dark');

// Pointer-outside check for closedby="any" fallback and returnValue reset.
const rect = { left: 100, right: 400, top: 100, bottom: 300 };
assert.strictEqual(ui.isPointerOutsideDialog({ clientX: 50, clientY: 150 }, rect), true);
assert.strictEqual(ui.isPointerOutsideDialog({ clientX: 200, clientY: 200 }, rect), false);

const fakeDialog = { returnValue: 'delete' };
assert.strictEqual(ui.consumeDialogReturnValue(fakeDialog), 'delete');
assert.strictEqual(fakeDialog.returnValue, '');

console.log('DIALOG_THEME_OK');
JS;

        $tmpScript = $this->compiledDir . '/dialog-theme-check.cjs';
        file_put_contents($tmpScript, $script);

        try {
            $cmd = sprintf('node %s %s 2>&1', escapeshellarg($tmpScript), escapeshellarg($publicPath));
            $output = [];
            $exitCode = 1;
            exec($cmd, $output, $exitCode);

            self::assertSame(0, $exitCode, implode("\n", $output));
            self::assertStringContainsString('DIALOG_THEME_OK', implode("\n", $output));
        } finally {
            if (is_file($tmpScript)) {
                unlink($tmpScript);
            }
        }
    }
}
