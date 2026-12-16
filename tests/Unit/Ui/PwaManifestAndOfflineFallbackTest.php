<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies UI-006: Web App Manifest, accessible CSP-safe offline fallback,
 * JS asset budget, and the service worker's strict public-static-asset allow-list
 * (authenticated pages and API responses must never enter Cache Storage).
 */
final class PwaManifestAndOfflineFallbackTest extends TestCase
{
    private const MAX_COMPRESSED_JS_BYTES = 30720;

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-pwa-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
        mkdir($this->compiledDir . '/errors', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->compiledDir . '/layouts/app.php', $this->compiledDir . '/errors/offline.php'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        foreach ([$this->compiledDir . '/layouts', $this->compiledDir . '/errors', $this->compiledDir] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testPublicPwaAssetsMatchSourceAssets(): void
    {
        $pairs = [
            'resources/assets/manifest.webmanifest' => 'public/assets/manifest.webmanifest',
            'resources/assets/svg/icon.svg' => 'public/assets/icon.svg',
            'resources/assets/offline.html' => 'public/assets/offline.html',
            'resources/assets/js/sw.js' => 'public/assets/sw.js',
            'resources/assets/js/pwa-register.js' => 'public/assets/pwa-register.js',
        ];

        foreach ($pairs as $source => $public) {
            $sourceContents = file_get_contents($this->root() . '/' . $source);
            $publicContents = file_get_contents($this->root() . '/' . $public);

            self::assertIsString($sourceContents, $source . ' must exist');
            self::assertIsString($publicContents, $public . ' must exist');
            self::assertSame($sourceContents, $publicContents, $public . ' must match ' . $source);
        }
    }

    public function testWebAppManifestIsValidAndReferencesExistingPublicIcons(): void
    {
        $raw = file_get_contents($this->root() . '/public/assets/manifest.webmanifest');
        self::assertIsString($raw);

        $manifest = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        self::assertSame('QuestionAnswer', $manifest['name'] ?? null);
        self::assertSame('Q&A', $manifest['short_name'] ?? null);
        self::assertSame('/', $manifest['start_url'] ?? null);
        self::assertSame('/', $manifest['scope'] ?? null);
        self::assertSame('standalone', $manifest['display'] ?? null);
        self::assertSame('#ffffff', $manifest['background_color'] ?? null);
        self::assertSame('#1f6f6a', $manifest['theme_color'] ?? null);

        self::assertIsArray($manifest['icons'] ?? null);
        self::assertNotEmpty($manifest['icons']);

        foreach ($manifest['icons'] as $icon) {
            self::assertIsArray($icon);
            $src = $icon['src'] ?? '';
            self::assertIsString($src);
            self::assertStringStartsWith('/assets/', $src);
            self::assertFileExists($this->root() . '/public' . $src);
        }
    }

    public function testOfflineHtmlFallbackIsAccessibleAndCspSafe(): void
    {
        $html = file_get_contents($this->root() . '/public/assets/offline.html');
        self::assertIsString($html);

        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        self::assertStringContainsString('<link rel="stylesheet" href="/assets/app.css">', $html);
        self::assertStringContainsString('<main id="main-content"', $html);
        self::assertStringContainsString('You are currently offline', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<style', $html);
        self::assertStringNotContainsString('style="', $html);
    }

    public function testOfflineViewTemplateCompilesAndEscapesUntrustedContent(): void
    {
        $source = file_get_contents($this->root() . '/resources/views/errors/offline.php');
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/errors/offline.php', $compiler->compile($source));

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $rendered = $engine->render('errors/offline', [
            'heading' => 'Offline <script>alert(1)</script>',
            'message' => 'No network connection.',
            'retryLabel' => 'Retry',
            'retryUrl' => 'javascript:alert(1)',
        ]);

        self::assertStringNotContainsString('<script>alert(1)</script>', $rendered);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $rendered);
        self::assertStringNotContainsString('javascript:', $rendered);
    }

    public function testAppShellIncludesManifestAndDeferredRegistrationScriptWhenProvided(): void
    {
        $source = file_get_contents($this->root() . '/resources/views/layouts/app.php');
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
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to main content',
            'primaryNavLabel' => 'Primary',
            'mobileNavLabel' => 'Mobile',
            'navItems' => [
                ['label' => 'Questions', 'href' => '/', 'active' => true],
            ],
            'content' => SafeHtml::fromSanitized('<p>Hello</p>'),
            'footerText' => 'Footer',
            'manifestUrl' => '/assets/manifest.webmanifest',
            'themeColor' => '#1f6f6a',
            'enablePwa' => true,
        ]);

        self::assertStringContainsString('<link rel="manifest" href="/assets/manifest.webmanifest">', $html);
        self::assertStringContainsString('<meta name="theme-color" content="#1f6f6a">', $html);
        self::assertStringContainsString('<script src="/assets/pwa-register.js" defer></script>', $html);
    }

    public function testPwaJavascriptStaysWellWithinThirtyKilobyteBudget(): void
    {
        $sw = file_get_contents($this->root() . '/public/assets/sw.js');
        $reg = file_get_contents($this->root() . '/public/assets/pwa-register.js');
        self::assertIsString($sw);
        self::assertIsString($reg);

        $compressed = gzencode($sw . "\n" . $reg, 9);
        self::assertIsString($compressed);

        self::assertLessThanOrEqual(
            self::MAX_COMPRESSED_JS_BYTES,
            strlen($compressed),
            'Compressed PWA JS exceeded 30 KB budget.'
        );
    }

    public function testServiceWorkerEnforcesPublicStaticAllowListAndNeverCachesAuthOrApi(): void
    {
        $swPath = $this->root() . '/public/assets/sw.js';
        $sw = file_get_contents($swPath);
        self::assertIsString($sw);

        // Static structural assertions (always run, even without Node).
        self::assertStringContainsString("OFFLINE_URL = '/assets/offline.html'", $sw);
        self::assertStringContainsString("'/api/'", $sw);
        self::assertStringContainsString("'/admin/'", $sw);
        self::assertStringContainsString("'/mcp/'", $sw);
        self::assertStringContainsString("cacheControl.includes('no-store')", $sw);
        self::assertStringContainsString("cacheControl.includes('private')", $sw);
        self::assertStringContainsString("headers.get('set-cookie')", $sw);
        self::assertStringContainsString("vary.includes('cookie')", $sw);
        self::assertStringContainsString("request.mode === 'navigate'", $sw);

        // Dynamic execution assertions via Node when available.
        $nodeCheck = $this->runNodePolicyCheck($swPath);

        if ($nodeCheck !== null) {
            self::assertSame(0, $nodeCheck['exitCode'], $nodeCheck['output']);
            self::assertStringContainsString('SW_POLICY_OK', $nodeCheck['output']);
        }
    }

    /**
     * @return array{exitCode: int, output: string}|null
     */
    private function runNodePolicyCheck(string $swPath): ?array
    {
        $nodeBinary = PHP_OS_FAMILY === 'Windows' ? 'where node' : 'command -v node';
        $whichOut = [];
        $whichCode = 1;
        exec($nodeBinary . ' 2>&1', $whichOut, $whichCode);

        if ($whichCode !== 0) {
            return null;
        }

        $script = <<<'JS'
const assert = require('assert');
const sw = require(process.argv[2]);
const origin = 'https://qa.example';

function makeHeaders(map) {
  const lower = new Map();
  for (const [k, v] of Object.entries(map || {})) {
    lower.set(k.toLowerCase(), v);
  }
  return {
    has: (k) => lower.has(k.toLowerCase()),
    get: (k) => lower.get(k.toLowerCase()) ?? null,
  };
}

function makeReq(url, opts = {}) {
  return {
    url,
    method: opts.method || 'GET',
    mode: opts.mode || 'cors',
    headers: makeHeaders(opts.headers || {}),
  };
}

function makeRes(opts = {}) {
  return {
    status: opts.status ?? 200,
    type: opts.type ?? 'basic',
    headers: makeHeaders(opts.headers || {}),
  };
}

// Positive: allow-listed public static assets and offline page are cacheable.
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/app.css'), origin), true);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/icon.svg'), origin), true);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/manifest.webmanifest'), origin), true);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/offline.html'), origin), true);
assert.strictEqual(
  sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/css', 'cache-control': 'public, max-age=31536000' } }), '/assets/app.css'),
  true
);
assert.strictEqual(
  sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'public, max-age=3600' } }), '/assets/offline.html'),
  true
);

// Negative: authenticated pages, navigation HTML, API, MCP, admin, and sw.js NEVER enter cache.
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/questions/42', { mode: 'navigate' }), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/admin/dashboard'), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/api/v1/questions'), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/mcp'), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/account'), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/sw.js'), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/app.css', { method: 'POST' }), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/app.css', { headers: { authorization: 'Bearer secret' } }), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/app.css', { headers: { cookie: 'qa_session=abc' } }), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq(origin + '/assets/app.css?token=123'), origin), false);
assert.strictEqual(sw.isCacheableRequest(makeReq('https://evil.example/assets/app.css'), origin), false);

// Negative: private, no-store, Set-Cookie, Vary: Cookie, JSON API, non-200, opaque responses NEVER enter cache.
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/css', 'cache-control': 'private, max-age=60' } }), '/assets/app.css'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/css', 'cache-control': 'no-store' } }), '/assets/app.css'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/css', 'set-cookie': 'qa_session=1; HttpOnly' } }), '/assets/app.css'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/css', 'vary': 'Cookie' } }), '/assets/app.css'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/css', 'vary': 'Authorization' } }), '/assets/app.css'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'application/json' } }), '/assets/data.json'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ headers: { 'content-type': 'text/html' } }), '/assets/other.html'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ status: 401, headers: { 'content-type': 'text/css' } }), '/assets/app.css'), false);
assert.strictEqual(sw.isCacheableResponse(makeRes({ type: 'opaque', headers: { 'content-type': 'text/css' } }), '/assets/app.css'), false);

console.log('SW_POLICY_OK');
JS;

        $tmpScript = $this->compiledDir . '/sw-policy-check.cjs';
        file_put_contents($tmpScript, $script);

        try {
            $cmd = sprintf('node %s %s 2>&1', escapeshellarg($tmpScript), escapeshellarg($swPath));
            $output = [];
            $exitCode = 1;
            exec($cmd, $output, $exitCode);

            return ['exitCode' => $exitCode, 'output' => implode("\n", $output)];
        } finally {
            if (is_file($tmpScript)) {
                unlink($tmpScript);
            }
        }
    }
}
