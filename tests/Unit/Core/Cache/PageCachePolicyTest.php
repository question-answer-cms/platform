<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Cache\PageCacheKey;
use QuestionAnswer\Core\Cache\PageCachePolicy;

#[CoversClass(PageCachePolicy::class)]
#[CoversClass(PageCacheKey::class)]
final class PageCachePolicyTest extends TestCase
{
    private function policy(): PageCachePolicy
    {
        return new PageCachePolicy();
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    private function request(string $method = 'GET', array $headers = [], array $cookies = []): Request
    {
        return new Request(method: $method, path: '/questions/42', headers: $headers, cookies: $cookies);
    }

    /**
     * @param array<string, string> $headers
     */
    private function response(int $status = 200, array $headers = ['Cache-Control' => 'public, max-age=60']): Response
    {
        return new Response($status, '<html></html>', $headers);
    }

    public function testAPublicAnonymousGetIsStorable(): void
    {
        self::assertTrue($this->policy()->isStorable($this->request(), $this->response()));
        self::assertNull($this->policy()->reason($this->request(), $this->response()));
    }

    public function testAPostIsNotStorable(): void
    {
        self::assertSame('method', $this->policy()->reason($this->request('POST'), $this->response()));
    }

    public function testANonOkStatusIsNotStorable(): void
    {
        self::assertSame('status', $this->policy()->reason($this->request(), $this->response(404)));
        self::assertSame('status', $this->policy()->reason($this->request(), $this->response(302)));
    }

    public function testAResponseWithSetCookieIsNotStorable(): void
    {
        $response = $this->response(200, ['Cache-Control' => 'public', 'Set-Cookie' => 'qa_session=abc']);

        self::assertSame('set-cookie', $this->policy()->reason($this->request(), $response));
    }

    public function testAPrivateResponseIsNotStorable(): void
    {
        self::assertSame('not-public', $this->policy()->reason($this->request(), $this->response(200, ['Cache-Control' => 'private, max-age=60'])));
    }

    public function testANoStoreResponseIsNotStorable(): void
    {
        self::assertSame('not-public', $this->policy()->reason($this->request(), $this->response(200, ['Cache-Control' => 'public, no-store'])));
    }

    public function testAResponseWithoutCacheControlIsNotStorable(): void
    {
        self::assertSame(
            'not-public',
            $this->policy()->reason($this->request(), $this->response(200, [])),
            'a response must opt in to caching; the absence of the header is not consent'
        );
    }

    public function testAResponseThatVariesByCookieIsNotStorable(): void
    {
        $response = $this->response(200, ['Cache-Control' => 'public', 'Vary' => 'Cookie, Accept-Language']);

        self::assertSame('vary-cookie', $this->policy()->reason($this->request(), $response));
    }

    public function testARequestWithASessionCookieIsNotStored(): void
    {
        $request = $this->request('GET', [], ['qa_session' => 'abc']);

        self::assertSame('session', $this->policy()->reason($request, $this->response()));
    }

    public function testARequestWithASessionCookieHeaderIsNotStored(): void
    {
        $request = $this->request('GET', ['Cookie' => 'theme=dark; qa_session=abc']);

        self::assertSame('session', $this->policy()->reason($request, $this->response()));
    }

    public function testARequestWithAnAuthorizationHeaderIsNotStored(): void
    {
        $request = $this->request('GET', ['Authorization' => 'Bearer abc']);

        self::assertSame('token', $this->policy()->reason($request, $this->response()));
    }

    public function testARequestWithAnApiKeyIsNotStored(): void
    {
        $request = $this->request('GET', ['X-Api-Key' => 'abc']);

        self::assertSame('token', $this->policy()->reason($request, $this->response()));
    }

    public function testAPendingMfaActorIsNotStored(): void
    {
        self::assertSame('pending-mfa', $this->policy()->reason($this->request(), $this->response(), true));
    }

    public function testHeadMayBeServedButIsNotStored(): void
    {
        $request = $this->request('HEAD');

        self::assertNull($this->policy()->mayServe($request), 'a HEAD hit must not boot the kernel');
        self::assertSame('method', $this->policy()->reason($request, $this->response()), 'but it is not the write path');
    }

    public function testASessionRequestMayNotBeServed(): void
    {
        $request = $this->request('GET', [], ['qa_session' => 'abc']);

        self::assertSame('session', $this->policy()->mayServe($request));
    }

    public function testAPendingMfaRequestMayNotBeServed(): void
    {
        self::assertSame('pending-mfa', $this->policy()->mayServe($this->request(), true));
    }

    public function testTheKeyDistinguishesLocale(): void
    {
        self::assertNotSame(
            PageCacheKey::build('/questions/42', [], 'en'),
            PageCacheKey::build('/questions/42', [], 'de-DE')
        );
    }

    public function testTheKeyDistinguishesRepresentation(): void
    {
        self::assertNotSame(
            PageCacheKey::build('/questions/42', [], 'en', 'html'),
            PageCacheKey::build('/questions/42', [], 'en', 'markdown')
        );
    }

    public function testTheKeyDistinguishesFormatVersion(): void
    {
        self::assertNotSame(
            PageCacheKey::build('/questions/42', [], 'en', 'html', 'default', 'v1'),
            PageCacheKey::build('/questions/42', [], 'en', 'html', 'default', 'v2')
        );
    }

    public function testTheKeyDistinguishesPathAndQuery(): void
    {
        $base = PageCacheKey::build('/questions/42', [], 'en');

        self::assertNotSame($base, PageCacheKey::build('/questions/43', [], 'en'));
        self::assertNotSame($base, PageCacheKey::build('/questions/42', ['page' => '2'], 'en'));
    }

    public function testTheQueryOrderDoesNotChangeTheKey(): void
    {
        self::assertSame(
            PageCacheKey::build('/questions', ['a' => '1', 'b' => '2'], 'en'),
            PageCacheKey::build('/questions', ['b' => '2', 'a' => '1'], 'en')
        );
    }

    public function testTheKeyCarriesThePublicVisibilityDimension(): void
    {
        self::assertStringContainsString('visibility=public', PageCacheKey::build('/questions/42', [], 'en'));
    }

    public function testTheKeyStaysWithinTheLengthLimitEvenForALongPath(): void
    {
        $key = PageCacheKey::build('/' . str_repeat('a', 400), [], 'en');

        self::assertTrue(\QuestionAnswer\Core\Cache\CacheKey::isValid($key));
    }
}
