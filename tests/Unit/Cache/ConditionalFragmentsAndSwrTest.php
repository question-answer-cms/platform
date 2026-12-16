<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Cache\ConditionalResponseResponder;
use QuestionAnswer\Core\Cache\FragmentCache;
use QuestionAnswer\Core\Cache\InMemoryCacheStore;
use QuestionAnswer\Core\Cache\TaggedVersionCache;

/**
 * Verifies PERF-009 (ADR 0003 D4): conditional requests return 304 without rendering,
 * hot fragments cache with honest keys and tag invalidation, and stale-while-revalidate
 * serves stale content only where explicitly allowed and never for invalidated or private data.
 */
final class ConditionalFragmentsAndSwrTest extends TestCase
{
    public function testConditionalGetReturns304WithoutInvokingRenderPipeline(): void
    {
        $responder = new ConditionalResponseResponder();
        $etag = '"rev-20261216-abc"';
        $lastModified = 1797400000;
        $renderCalls = 0;

        $render = static function () use (&$renderCalls): Response {
            $renderCalls++;

            return new Response(200, '<h1>Expensive SSR body</h1>');
        };

        // Matching If-None-Match returns 304 with zero renders.
        $notModified = $responder->respond(
            request: new Request('GET', '/questions/42', headers: ['if-none-match' => $etag]),
            etag: $etag,
            lastModified: $lastModified,
            render: $render,
            maxAgeSeconds: 300,
            isPublic: true,
            allowStaleWhileRevalidate: true,
            staleWhileRevalidateSeconds: 60,
        );

        self::assertSame(304, $notModified->status);
        self::assertSame('', $notModified->body);
        self::assertSame(0, $renderCalls, 'Conditional 304 must not invoke the render pipeline.');
        self::assertSame($etag, $notModified->headers['ETag']);
        self::assertSame('public, max-age=300, stale-while-revalidate=60', $notModified->headers['Cache-Control']);

        // Matching If-Modified-Since also returns 304 with zero renders.
        $notModifiedDate = $responder->respond(
            request: new Request('GET', '/questions/42', headers: ['if-modified-since' => gmdate('D, d M Y H:i:s', $lastModified) . ' GMT']),
            etag: $etag,
            lastModified: $lastModified,
            render: $render,
        );

        self::assertSame(304, $notModifiedDate->status);
        self::assertSame(0, $renderCalls);

        // Non-matching ETag renders once and returns 200 without stale-while-revalidate when not opted in.
        $fresh = $responder->respond(
            request: new Request('GET', '/questions/42', headers: ['if-none-match' => '"old-etag"']),
            etag: $etag,
            lastModified: $lastModified,
            render: $render,
            maxAgeSeconds: 300,
            isPublic: true,
            allowStaleWhileRevalidate: false,
            staleWhileRevalidateSeconds: 60,
        );

        self::assertSame(200, $fresh->status);
        self::assertSame(1, $renderCalls);
        $freshControl = $fresh->headers['Cache-Control'];
        self::assertIsString($freshControl);
        self::assertSame('public, max-age=300', $freshControl);
        self::assertStringNotContainsString('stale-while-revalidate', $freshControl);
    }

    public function testPrivateResponsesNeverEmitStaleWhileRevalidate(): void
    {
        $responder = new ConditionalResponseResponder();

        $response = $responder->respond(
            request: new Request('GET', '/account/profile'),
            etag: '"priv-1"',
            lastModified: null,
            render: static fn (): Response => new Response(200, 'private'),
            maxAgeSeconds: 300,
            isPublic: false,
            allowStaleWhileRevalidate: true,
            staleWhileRevalidateSeconds: 120,
        );

        self::assertSame('private, no-store, max-age=0', $response->headers['Cache-Control']);
        self::assertSame('Cookie', $response->headers['Vary']);
    }

    public function testHotFragmentsCacheWithHonestKeysAndTagInvalidation(): void
    {
        $now = 1797400000;
        $tagged = new TaggedVersionCache(new InMemoryCacheStore(), static function () use (&$now): int {
            return $now;
        });
        $fragments = new FragmentCache($tagged);

        $renders = 0;
        $renderNav = static function (string $label) use (&$renders): string {
            $renders++;

            return sprintf('<nav>%s #%d</nav>', $label, $renders);
        };

        // First render populates cache; second hit returns cached HTML without re-rendering.
        $first = $fragments->remember('sidebar.topics', 'en', 'light', Visibility::PUBLIC, ['topic:list'], static fn (): string => $renderNav('EN-Light'));
        $second = $fragments->remember('sidebar.topics', 'en', 'light', Visibility::PUBLIC, ['topic:list'], static fn (): string => $renderNav('EN-Light'));

        self::assertSame('<nav>EN-Light #1</nav>', $first);
        self::assertSame($first, $second);
        self::assertSame(1, $renders);

        // Distinct locale or theme does not collide with EN-Light.
        $dark = $fragments->remember('sidebar.topics', 'en', 'dark', Visibility::PUBLIC, ['topic:list'], static fn (): string => $renderNav('EN-Dark'));
        self::assertSame('<nav>EN-Dark #2</nav>', $dark);

        // Tag invalidation immediately forces a fresh render even if SWR is enabled.
        $fragments->invalidateTags(['topic:list']);
        $afterInvalidation = $fragments->remember(
            'sidebar.topics',
            'en',
            'light',
            Visibility::PUBLIC,
            ['topic:list'],
            static fn (): string => $renderNav('EN-Light'),
            ttlSeconds: 300,
            allowStaleWhileRevalidate: true,
            staleSeconds: 120,
        );

        self::assertSame('<nav>EN-Light #3</nav>', $afterInvalidation);
        self::assertSame(3, $renders);

        // Non-public visibility bypasses shared cache completely (SEC-D-04).
        $priv1 = $fragments->remember('sidebar.topics', 'en', 'light', Visibility::PRIVATE, ['topic:list'], static fn (): string => $renderNav('Private'));
        $priv2 = $fragments->remember('sidebar.topics', 'en', 'light', Visibility::PRIVATE, ['topic:list'], static fn (): string => $renderNav('Private'));
        self::assertNotSame($priv1, $priv2);
        self::assertSame(5, $renders);
    }

    public function testStaleWhileRevalidateServesStaleOnlyWhereExplicitlyAllowed(): void
    {
        $now = 1000;
        $tagged = new TaggedVersionCache(new InMemoryCacheStore(), static function () use (&$now): int {
            return $now;
        });
        $fragments = new FragmentCache($tagged);

        $renders = 0;
        $revalidations = 0;

        $render = static function () use (&$renders): string {
            $renders++;

            return '<section>v' . $renders . '</section>';
        };

        // Store at t=1000: fresh until 1060, stale window until 1180.
        $initial = $fragments->remember(
            fragmentName: 'feed.trending',
            locale: 'en',
            theme: 'system',
            visibility: Visibility::PUBLIC,
            tags: ['question:list'],
            render: $render,
            ttlSeconds: 60,
            allowStaleWhileRevalidate: true,
            staleSeconds: 120,
        );
        self::assertSame('<section>v1</section>', $initial);
        self::assertSame(1, $renders);

        // Advance to t=1080 (expired, within stale window): opt-in SWR serves stale and triggers background revalidate.
        $now = 1080;
        $servedStale = $fragments->remember(
            fragmentName: 'feed.trending',
            locale: 'en',
            theme: 'system',
            visibility: Visibility::PUBLIC,
            tags: ['question:list'],
            render: $render,
            ttlSeconds: 60,
            allowStaleWhileRevalidate: true,
            staleSeconds: 120,
            onBackgroundRevalidate: static function () use (&$revalidations): void {
                $revalidations++;
            },
        );
        self::assertSame('<section>v1</section>', $servedStale);
        self::assertSame(1, $renders);
        self::assertSame(1, $revalidations);

        // Same timestamp, but allowStaleWhileRevalidate=false: refuses stale and renders fresh synchronously.
        $refusedStale = $fragments->remember(
            fragmentName: 'feed.trending',
            locale: 'en',
            theme: 'system',
            visibility: Visibility::PUBLIC,
            tags: ['question:list'],
            render: $render,
            ttlSeconds: 60,
            allowStaleWhileRevalidate: false,
            staleSeconds: 120,
        );
        self::assertSame('<section>v2</section>', $refusedStale);
        self::assertSame(2, $renders);

        // Advance past TTL + stale window (t=1400): even opt-in SWR must render fresh.
        $now = 1400;
        $expired = $fragments->remember(
            fragmentName: 'feed.trending',
            locale: 'en',
            theme: 'system',
            visibility: Visibility::PUBLIC,
            tags: ['question:list'],
            render: $render,
            ttlSeconds: 60,
            allowStaleWhileRevalidate: true,
            staleSeconds: 120,
        );
        self::assertSame('<section>v3</section>', $expired);
        self::assertSame(3, $renders);
    }
}
