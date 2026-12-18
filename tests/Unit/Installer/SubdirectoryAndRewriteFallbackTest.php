<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Http\CompiledRouter;
use QuestionAnswer\Core\Http\LocaleUrlGenerator;
use QuestionAnswer\Modules\Installer\DeploymentUrlConfig;
use QuestionAnswer\Modules\Installer\RewriteCapabilityDetector;
use QuestionAnswer\Modules\Installer\SelfHttpProbe;
use QuestionAnswer\Modules\Installer\SubdirectoryAndFallbackUrlGenerator;
use QuestionAnswer\Modules\Installer\SubdirectoryRequestNormalizer;

/**
 * Positive and fail-closed negative tests for subdirectory deployments and
 * `index.php` no-rewrite fallback (INS-004, SEC-J-01).
 */
final class SubdirectoryAndRewriteFallbackTest extends TestCase
{
    public function testSubdirectoryModeWithRewriteGeneratesCanonicalUrlsCookiesAndAssets(): void
    {
        $config = DeploymentUrlConfig::fromBaseUrl('https://example.com/community/qa/', rewriteEnabled: true);
        $urls = new SubdirectoryAndFallbackUrlGenerator($this->createInnerUrlGenerator(), $config);

        self::assertSame('https://example.com', $config->origin);
        self::assertSame('/community/qa', $config->basePath);
        self::assertSame('/community/qa/', $config->cookiePath());
        self::assertSame('__Secure-qa_session', $config->cookieName('qa_session'));
        self::assertSame(
            '__Secure-qa_session=tok123; Path=/community/qa/; Max-Age=3600; Secure; HttpOnly; SameSite=Lax',
            $config->formatSetCookieHeader('qa_session', 'tok123', maxAge: 3600),
        );

        self::assertSame('/community/qa/', $urls->path('home'));
        self::assertSame('https://example.com/community/qa/', $urls->absolute('home'));
        self::assertSame(
            '/community/qa/questions/42?sort=votes',
            $urls->path('question.show', ['id' => 42], ['sort' => 'votes']),
        );
        self::assertSame(
            'https://example.com/community/qa/de/questions/42',
            $urls->absolute('question.show', ['id' => 42, 'locale' => 'de']),
        );
        self::assertSame('/community/qa/assets/app.css?v=1', $urls->asset('assets/app.css?v=1'));
        self::assertSame(
            'https://example.com/community/qa/assets/app.css',
            $urls->absoluteAsset('/assets/app.css'),
        );
    }

    public function testRootNoRewriteModeUsesIndexPhpForRoutesAndDirectPathsForAssets(): void
    {
        $config = new DeploymentUrlConfig('https://example.com', basePath: '', rewriteEnabled: false);
        $urls = new SubdirectoryAndFallbackUrlGenerator($this->createInnerUrlGenerator(), $config);

        self::assertSame('/', $config->cookiePath());
        self::assertSame('__Host-qa_session', $config->cookieName('qa_session'));
        self::assertSame(
            '__Host-qa_session=tok123; Path=/; Secure; HttpOnly; SameSite=Strict',
            $config->formatSetCookieHeader('qa_session', 'tok123', sameSite: 'Strict'),
        );

        self::assertSame('/index.php/', $urls->path('home'));
        self::assertSame('https://example.com/index.php/', $urls->absolute('home'));
        self::assertSame(
            '/index.php/questions/42?page=2',
            $urls->path('question.show', ['id' => 42], ['page' => 2]),
        );
        self::assertSame(
            'https://example.com/index.php/de/questions/42',
            $urls->absolute('question.show', ['id' => 42, 'locale' => 'de']),
        );
        self::assertSame('/assets/app.css', $urls->asset('assets/app.css'));
        self::assertSame('https://example.com/assets/app.css', $urls->absoluteAsset('assets/app.css'));
    }

    public function testSubdirectoryAndNoRewriteCombinedModeWorksEndToEndWithRouter(): void
    {
        $config = new DeploymentUrlConfig('https://example.com', basePath: '/community/qa', rewriteEnabled: false);
        $urls = new SubdirectoryAndFallbackUrlGenerator($this->createInnerUrlGenerator(), $config);
        $normalizer = new SubdirectoryRequestNormalizer($config);
        $router = $this->createCompiledRouter();

        self::assertSame('/community/qa/index.php/questions/42', $urls->path('question.show', ['id' => 42]));
        self::assertSame(
            'https://example.com/community/qa/index.php/questions/42',
            $urls->absolute('question.show', ['id' => 42]),
        );
        self::assertSame('/community/qa/assets/app.css', $urls->asset('assets/app.css'));

        // PATH_INFO fallback request
        $captured = null;
        $response = $normalizer->process(
            new Request('GET', '/community/qa/index.php/questions/42', ['sort' => 'newest']),
            static function (Request $req) use ($router, &$captured): Response {
                $captured = $req;
                $match = $router->match($req->method, $req->path);

                return new Response(
                    $match !== null ? 200 : 404,
                    $match !== null ? $match->name . ':' . ($match->parameters['id'] ?? '') : 'miss',
                );
            },
        );

        self::assertSame(200, $response->status);
        self::assertSame('question.show:42', $response->body);
        self::assertInstanceOf(Request::class, $captured);
        self::assertSame('/questions/42', $captured->path);
        self::assertSame(['sort' => 'newest'], $captured->query);
        self::assertSame('/community/qa/', $captured->attribute(SubdirectoryRequestNormalizer::ATTR_COOKIE_PATH));
        self::assertSame('/community/qa', $captured->attribute(SubdirectoryRequestNormalizer::ATTR_BASE_PATH));
        self::assertFalse($captured->attribute(SubdirectoryRequestNormalizer::ATTR_REWRITE_ENABLED));

        // Query-string fallback (?r=/questions/42) strips r while keeping other query params
        $capturedQueryFallback = null;
        $queryResponse = $normalizer->process(
            new Request('GET', '/community/qa/index.php', ['r' => '/questions/99', 'sort' => 'votes']),
            static function (Request $req) use ($router, &$capturedQueryFallback): Response {
                $capturedQueryFallback = $req;
                $match = $router->match($req->method, $req->path);

                return new Response(
                    $match !== null ? 200 : 404,
                    $match !== null ? $match->name . ':' . ($match->parameters['id'] ?? '') : 'miss',
                );
            },
        );

        self::assertSame(200, $queryResponse->status);
        self::assertSame('question.show:99', $queryResponse->body);
        self::assertInstanceOf(Request::class, $capturedQueryFallback);
        self::assertSame('/questions/99', $capturedQueryFallback->path);
        self::assertSame(['sort' => 'votes'], $capturedQueryFallback->query);

        // Bare subdirectory root maps to /
        $rootResponse = $normalizer->process(
            new Request('GET', '/community/qa'),
            static fn (Request $req): Response => new Response(200, $req->path),
        );
        self::assertSame(200, $rootResponse->status);
        self::assertSame('/', $rootResponse->body);
    }

    public function testDetectFromServerUsesScriptNameAndIgnoresUntrustedHeaders(): void
    {
        $sub = DeploymentUrlConfig::detectFromServer(
            [
                'SCRIPT_NAME' => '/forum/qa/index.php',
                'HTTP_HOST' => 'attacker.example',
                'HTTP_X_FORWARDED_PREFIX' => '/evil',
            ],
            'https://trusted.example',
            rewriteEnabled: false,
        );

        self::assertSame('https://trusted.example', $sub->origin);
        self::assertSame('/forum/qa', $sub->basePath);
        self::assertFalse($sub->rewriteEnabled);
        self::assertSame('/forum/qa/', $sub->cookiePath());

        $root = DeploymentUrlConfig::detectFromServer(
            ['SCRIPT_NAME' => '/index.php'],
            'https://trusted.example',
            rewriteEnabled: true,
        );

        self::assertSame('', $root->basePath);
        self::assertSame('/', $root->cookiePath());
    }

    public function testRewriteCapabilityDetectorFailsClosedWhenCleanUrlProbeFails(): void
    {
        $probedUrls = [];
        $okDetector = new RewriteCapabilityDetector($this->createProbe(200, $probedUrls));
        $okConfig = $okDetector->detectConfig('https://example.com', '/qa');

        self::assertTrue($okConfig->rewriteEnabled);
        self::assertSame(['https://example.com/qa/healthz'], $probedUrls);

        foreach ([404, 500, 0] as $failingStatus) {
            $urls = [];
            $detector = new RewriteCapabilityDetector($this->createProbe($failingStatus, $urls));
            $fallbackConfig = $detector->detectConfig('https://example.com', '/qa');

            self::assertFalse(
                $fallbackConfig->rewriteEnabled,
                sprintf('Probe status %d must fail closed to index.php fallback.', $failingStatus),
            );
        }
    }

    public function testNormalizerRejectsRequestsOutsideSubdirectoryBoundaryWith404(): void
    {
        $config = new DeploymentUrlConfig('https://example.com', '/qa', rewriteEnabled: true);
        $normalizer = new SubdirectoryRequestNormalizer($config);
        $nextCalled = false;

        foreach (['/other/questions/42', '/qa-admin/questions/42', '/'] as $outsidePath) {
            $response = $normalizer->process(
                new Request('GET', $outsidePath),
                static function (Request $req) use (&$nextCalled): Response {
                    $nextCalled = true;

                    return new Response(200, $req->path);
                },
            );

            self::assertSame(404, $response->status, "Path {$outsidePath} must be rejected outside /qa.");
            self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        }

        self::assertFalse($nextCalled);
    }

    public function testNormalizerRejectsTraversalDoubleSlashAndMalformedFallbackWith400(): void
    {
        $config = new DeploymentUrlConfig('https://example.com', '/qa', rewriteEnabled: false);
        $normalizer = new SubdirectoryRequestNormalizer($config);
        $nextCalled = false;

        $malformedRequests = [
            new Request('GET', '/qa/../etc/passwd'),
            new Request('GET', '/qa/index.php/../secret'),
            new Request('GET', '/qa/index.php//evil.com'),
            new Request('GET', '/qa/index.php\\admin'),
            new Request('GET', '/qa/index.php', ['r' => '/../secret']),
            new Request('GET', '/qa/index.php', ['r' => '//evil.com/phish']),
            new Request('GET', '/qa/index.php', ['r' => 'https://evil.com']),
            new Request('GET', '/qa/index.php', ['r' => ['nested']]),
        ];

        foreach ($malformedRequests as $request) {
            $response = $normalizer->process(
                $request,
                static function (Request $req) use (&$nextCalled): Response {
                    $nextCalled = true;

                    return new Response(200, $req->path);
                },
            );

            self::assertSame(400, $response->status);
            self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        }

        self::assertFalse($nextCalled);
    }

    public function testConfigAndAssetGeneratorRejectUnsafeInputs(): void
    {
        $invalidOrigins = [
            '',
            'javascript://example.com',
            'https://user:pass@example.com',
            'https://example.com/with-path',
            "https://example.com\r\nX-Injected: 1",
        ];

        foreach ($invalidOrigins as $origin) {
            try {
                new DeploymentUrlConfig($origin);
                self::fail("Origin '{$origin}' should have been rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $invalidBasePaths = ['no-leading-slash', '/qa/../admin', '/qa//nested', '/qa?x=1', '/qa\\win'];

        foreach ($invalidBasePaths as $basePath) {
            try {
                new DeploymentUrlConfig('https://example.com', $basePath);
                self::fail("Base path '{$basePath}' should have been rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $config = new DeploymentUrlConfig('http://localhost:8080', '/qa', rewriteEnabled: false);
        $urls = new SubdirectoryAndFallbackUrlGenerator($this->createInnerUrlGenerator(), $config);

        foreach (['../config.php', '//evil.com/app.js', 'https://evil.com/app.js', 'javascript:alert(1)', 'a\\b.css'] as $asset) {
            try {
                $urls->asset($asset);
                self::fail("Asset path '{$asset}' should have been rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // SameSite=None without Secure must be refused
        $this->expectException(InvalidArgumentException::class);
        $config->formatSetCookieHeader('qa_session', 'tok', sameSite: 'None', secure: false);
    }

    private function createInnerUrlGenerator(): LocaleUrlGenerator
    {
        return new LocaleUrlGenerator(
            routes: [
                'home' => '/',
                'question.show' => '/questions/{id}',
            ],
            baseUrl: 'https://example.com',
            availableLocales: ['en', 'de'],
            defaultLocale: 'en',
        );
    }

    private function createCompiledRouter(): CompiledRouter
    {
        return CompiledRouter::fromRoutes([
            [
                'methods' => ['GET'],
                'path' => '/',
                'name' => 'home',
                'handler' => 'home',
            ],
            [
                'methods' => ['GET'],
                'path' => '/questions/{id:int}',
                'name' => 'question.show',
                'handler' => 'question.show',
            ],
        ]);
    }

    /**
     * @param list<string> $probedUrls
     */
    private function createProbe(int $status, array &$probedUrls): SelfHttpProbe
    {
        return new class ($status, $probedUrls) implements SelfHttpProbe {
            /**
             * @param list<string> $probedUrls
             */
            public function __construct(
                private readonly int $status,
                private array &$probedUrls,
            ) {
            }

            public function probeStatus(string $url): int
            {
                $this->probedUrls[] = $url;

                return $this->status;
            }
        };
    }
}
