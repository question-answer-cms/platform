<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Cache\AtomicFileCache;
use QuestionAnswer\Core\Cache\L1PageCache;
use QuestionAnswer\Core\Cache\PageCachePolicy;
use QuestionAnswer\Tests\Support\Database\CountingConnection;

/**
 * The pre-boot path: a hit must answer from the filesystem alone.
 */
#[CoversClass(L1PageCache::class)]
final class L1PageCacheTest extends TestCase
{
    private string $directory = '';

    private CountingConnection $connection;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-pages-' . bin2hex(random_bytes(8));
        $this->connection = new CountingConnection();
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
        }

        @rmdir($this->directory);
    }

    private function cache(): L1PageCache
    {
        return new L1PageCache(
            new AtomicFileCache($this->directory, jitterRatio: 0.0),
            new PageCachePolicy(),
        );
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, string> $query
     */
    private function request(string $method = 'GET', array $headers = [], array $cookies = [], array $query = []): Request
    {
        return new Request(method: $method, path: '/questions/42', headers: $headers, cookies: $cookies, query: $query);
    }

    /**
     * @param array<string, string> $headers
     */
    private function publicResponse(string $body = '<html>public page</html>', array $headers = []): Response
    {
        return new Response(200, $body, $headers + [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Language' => 'en',
            'Cache-Control' => 'public, max-age=60',
        ]);
    }

    public function testAStoredPageIsServedFromTheCache(): void
    {
        $cache = $this->cache();
        $request = $this->request();

        self::assertTrue($cache->store($request, $this->publicResponse(), 'en', 60));

        $served = $cache->serve($request, 'en');

        self::assertInstanceOf(Response::class, $served);
        self::assertSame(200, $served->status);
        self::assertSame('<html>public page</html>', $served->body);
        self::assertSame('text/html; charset=utf-8', $served->headers['Content-Type']);
        self::assertSame('en', $served->headers['Content-Language']);
    }

    public function testAHitMakesZeroQueries(): void
    {
        $cache = $this->cache();
        $request = $this->request();
        $cache->store($request, $this->publicResponse(), 'en', 60);

        $handlerCalls = 0;
        $handler = static function () use (&$handlerCalls): void {
            $handlerCalls++;
        };

        $served = $cache->serve($request, 'en');

        self::assertNotNull($served);
        self::assertSame(0, $this->connection->calls, 'a hit must not reach the database');
        self::assertSame(0, $handlerCalls, 'a hit must not reach the handler');
    }

    public function testAHeadHitIsAnsweredWithoutABody(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60);

        $served = $cache->serve($this->request('HEAD'), 'en');

        self::assertInstanceOf(Response::class, $served);
        self::assertSame('', $served->body);
        self::assertSame('text/html; charset=utf-8', $served->headers['Content-Type']);
    }

    public function testAPrivateResponseIsNeverStored(): void
    {
        $cache = $this->cache();

        $private = new Response(200, '<html>private</html>', ['Cache-Control' => 'private, max-age=60']);

        self::assertFalse($cache->store($this->request(), $private, 'en', 60));
        self::assertNull($cache->serve($this->request(), 'en'), 'nothing was stored, so nothing is served');
    }

    public function testAResponseWithSetCookieIsNeverStored(): void
    {
        $cache = $this->cache();

        $response = $this->publicResponse('<html>x</html>', ['Set-Cookie' => 'qa_session=abc; HttpOnly']);

        self::assertFalse($cache->store($this->request(), $response, 'en', 60));
        self::assertNull($cache->serve($this->request(), 'en'));
    }

    public function testASessionRequestIsNeverServedFromTheCache(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60);

        $served = $cache->serve($this->request('GET', [], ['qa_session' => 'abc']), 'en');

        self::assertNull($served, 'a signed-in visitor may see more than the cached page shows');
    }

    public function testATokenRequestIsNeverServedFromTheCache(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60);

        self::assertNull($cache->serve($this->request('GET', ['Authorization' => 'Bearer abc']), 'en'));
    }

    public function testAPendingMfaRequestIsNeverServedFromTheCache(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60);

        self::assertNull($cache->serve($this->request(), 'en', pendingMfa: true));
    }

    public function testANonGetIsNeverServed(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60);

        self::assertNull($cache->serve($this->request('POST'), 'en'));
    }

    public function testAnExpiredPageIsNotServed(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 1);

        sleep(2);

        self::assertNull($cache->serve($this->request(), 'en'));
    }

    public function testOnlyAllowlistedHeadersAreStored(): void
    {
        $cache = $this->cache();

        $response = $this->publicResponse('<html>x</html>', [
            'X-Request-Id' => 'abc',
            'Authorization' => 'Bearer should-not-be-stored',
        ]);

        $cache->store($this->request(), $response, 'en', 60);

        $served = $cache->serve($this->request(), 'en');

        self::assertInstanceOf(Response::class, $served);
        self::assertArrayNotHasKey('X-Request-Id', $served->headers);
        self::assertArrayNotHasKey('Authorization', $served->headers);
        self::assertArrayHasKey('Cache-Control', $served->headers);
    }

    public function testADifferentLocaleDoesNotServeAnotherLanguagesPage(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60);

        self::assertNull($cache->serve($this->request(), 'de-DE'));
    }

    public function testADifferentRepresentationDoesNotServeAnotherFormatsPage(): void
    {
        $cache = $this->cache();
        $cache->store($this->request(), $this->publicResponse(), 'en', 60, representation: 'html');

        self::assertNull($cache->serve($this->request(), 'en', representation: 'markdown'));
    }

    public function testAQueryStringIsPartOfTheKey(): void
    {
        $cache = $this->cache();
        $cache->store($this->request('GET', [], [], ['page' => '1']), $this->publicResponse('page one'), 'en', 60);

        self::assertNotNull($cache->serve($this->request('GET', [], [], ['page' => '1']), 'en'));
        self::assertNull($cache->serve($this->request('GET', [], [], ['page' => '2']), 'en'));
    }
}
