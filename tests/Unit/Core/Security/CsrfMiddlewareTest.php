<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Security\CsrfMiddleware;
use QuestionAnswer\Core\Security\SecurityHeaders;
use QuestionAnswer\Core\Security\SecurityHeadersMiddleware;
use QuestionAnswer\Core\Security\SessionCookie;
use QuestionAnswer\Core\Security\SessionCsrfTokenManager;
use QuestionAnswer\Tests\Support\Security\InMemoryCsrfTokenStore;

#[CoversClass(CsrfMiddleware::class)]
#[CoversClass(SessionCsrfTokenManager::class)]
#[CoversClass(SecurityHeaders::class)]
#[CoversClass(SecurityHeadersMiddleware::class)]
final class CsrfMiddlewareTest extends TestCase
{
    private const SESSION = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private InMemoryCsrfTokenStore $store;

    private SessionCsrfTokenManager $tokens;

    protected function setUp(): void
    {
        $this->store = new InMemoryCsrfTokenStore();
        $this->tokens = new SessionCsrfTokenManager($this->store);
    }

    private function middleware(): CsrfMiddleware
    {
        return new CsrfMiddleware($this->tokens);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    private function request(
        string $method = 'POST',
        array $headers = [],
        array $cookies = [],
        string $body = '',
    ): Request {
        return new Request(
            method: $method,
            path: '/settings',
            headers: $headers,
            cookies: $cookies,
            body: $body,
            scheme: 'https',
            host: 'example.com',
        );
    }

    /**
     * @return callable(Request): Response
     */
    private function passThrough(): callable
    {
        return static fn (Request $request): Response => new Response(200, 'ok');
    }

    /**
     * @return array<string, string>
     */
    private function sessionCookies(): array
    {
        return [SessionCookie::NAME => self::SESSION];
    }

    public function testATokenIsStableForTheSameSessionAndPurpose(): void
    {
        $first = $this->tokens->token(self::SESSION);
        $second = $this->tokens->token(self::SESSION);

        self::assertSame($first, $second);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
    }

    public function testTokensAreScopedByPurpose(): void
    {
        self::assertNotSame(
            $this->tokens->token(self::SESSION, 'login'),
            $this->tokens->token(self::SESSION, 'settings')
        );
    }

    public function testVerificationRejectsAWrongToken(): void
    {
        $this->tokens->token(self::SESSION);

        self::assertFalse($this->tokens->verify(self::SESSION, 'not-the-token'));
    }

    public function testVerificationRejectsAnEmptyToken(): void
    {
        $this->tokens->token(self::SESSION);

        self::assertFalse($this->tokens->verify(self::SESSION, ''));
    }

    public function testVerificationFailsClosedWhenNoTokenWasIssued(): void
    {
        self::assertFalse($this->tokens->verify(self::SESSION, 'anything'));
    }

    public function testRotationInvalidatesTheOldToken(): void
    {
        $old = $this->tokens->token(self::SESSION);
        $new = $this->tokens->rotate(self::SESSION);

        self::assertNotSame($old, $new);
        self::assertFalse($this->tokens->verify(self::SESSION, $old));
        self::assertTrue($this->tokens->verify(self::SESSION, $new));
    }

    public function testASafeMethodPassesWithoutAToken(): void
    {
        $response = $this->middleware()->process($this->request('GET', [], $this->sessionCookies()), $this->passThrough());

        self::assertSame(200, $response->status);
    }

    public function testAStateChangingRequestWithTokenAndOriginPasses(): void
    {
        $token = $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request('POST', ['origin' => 'https://example.com', 'x-csrf-token' => $token], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(200, $response->status);
    }

    public function testAMissingTokenIsRefused(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', ['origin' => 'https://example.com'], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(403, $response->status);
    }

    public function testAWrongTokenIsRefused(): void
    {
        $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request('POST', ['origin' => 'https://example.com', 'x-csrf-token' => 'wrong'], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(403, $response->status);
    }

    public function testACrossOriginPostIsRefused(): void
    {
        $token = $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request('POST', ['origin' => 'https://evil.example', 'x-csrf-token' => $token], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(403, $response->status);
    }

    public function testASameSiteFetchMetadataPasses(): void
    {
        $token = $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request('POST', ['sec-fetch-site' => 'same-origin', 'x-csrf-token' => $token], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(200, $response->status);
    }

    public function testACrossSiteFetchMetadataIsRefused(): void
    {
        $token = $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request('POST', ['sec-fetch-site' => 'cross-site', 'x-csrf-token' => $token], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(403, $response->status);
    }

    public function testARequestWithNoOriginEvidenceIsRefused(): void
    {
        $token = $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request('POST', ['x-csrf-token' => $token], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame(403, $response->status, 'missing evidence is not a pass');
    }

    public function testAFormFieldTokenIsAccepted(): void
    {
        $token = $this->tokens->token(self::SESSION);

        $response = $this->middleware()->process(
            $this->request(
                'POST',
                ['origin' => 'https://example.com', 'content-type' => 'application/x-www-form-urlencoded'],
                $this->sessionCookies(),
                '_token=' . $token
            ),
            $this->passThrough()
        );

        self::assertSame(200, $response->status);
    }

    public function testAStateChangingRequestWithoutASessionIsRefused(): void
    {
        // No pre-session cookie: nothing to verify against, so the request cannot be trusted.
        $response = $this->middleware()->process(
            $this->request('POST', ['origin' => 'https://example.com', 'x-csrf-token' => $this->tokens->token(self::SESSION)]),
            $this->passThrough()
        );

        self::assertSame(403, $response->status);
    }

    public function testABearerRequestThatAlsoSendsASessionCookieIsRefused(): void
    {
        $response = $this->middleware()->process(
            $this->request(
                'POST',
                ['authorization' => 'Bearer api-token', 'origin' => 'https://example.com'],
                $this->sessionCookies()
            ),
            $this->passThrough()
        );

        self::assertSame(403, $response->status);
    }

    public function testABearerRequestWithoutACookieDoesNotNeedAToken(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', ['authorization' => 'Bearer api-token']),
            $this->passThrough()
        );

        self::assertSame(200, $response->status);
    }

    public function testTheRefusalIsNotCacheable(): void
    {
        $response = $this->middleware()->process(
            $this->request('POST', ['origin' => 'https://example.com'], $this->sessionCookies()),
            $this->passThrough()
        );

        self::assertSame('private, no-store', $response->headers['Cache-Control']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
    }


    private function header(Response $response, string $name): string
    {
        $value = $response->headers[$name] ?? '';

        return is_array($value) ? implode(', ', $value) : $value;
    }
    public function testTheHeadersContainTheHardeningSet(): void
    {
        $headers = (new SecurityHeaders())->headers('nonce-value', https: true);

        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('DENY', $headers['X-Frame-Options']);
        self::assertSame('same-origin', $headers['Cross-Origin-Opener-Policy']);
        self::assertStringContainsString("nonce-nonce-value", $headers['Content-Security-Policy']);
        self::assertStringContainsString("frame-ancestors 'none'", $headers['Content-Security-Policy']);
        self::assertArrayHasKey('Strict-Transport-Security', $headers);
    }

    public function testHstsIsOmittedOverPlainHttp(): void
    {
        $headers = (new SecurityHeaders())->headers('n', https: false);

        self::assertArrayNotHasKey('Strict-Transport-Security', $headers);
    }

    public function testTheMiddlewareAddsHeadersAndExposesTheNonceToTheRenderer(): void
    {
        $seenNonce = null;

        $middleware = new SecurityHeadersMiddleware(new SecurityHeaders());

        $response = $middleware->process(
            $this->request('GET'),
            function (Request $request) use (&$seenNonce): Response {
                $seenNonce = $request->attribute(SecurityHeaders::CSP_ATTRIBUTE);

                return new Response(200, 'ok');
            }
        );

        self::assertIsString($seenNonce);
        self::assertNotSame('', $seenNonce);
        self::assertStringContainsString('nonce-' . $seenNonce, $this->header($response, 'Content-Security-Policy'));
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
    }

    public function testTheMiddlewareKeepsAHeaderTheApplicationSet(): void
    {
        $response = (new SecurityHeadersMiddleware())->process(
            $this->request('GET'),
            static fn (Request $request): Response => new Response(200, 'ok', ['Cache-Control' => 'public, max-age=60'])
        );

        self::assertSame('public, max-age=60', $response->headers['Cache-Control']);
    }

    public function testEachResponseGetsItsOwnNonce(): void
    {
        $headers = new SecurityHeaders();

        self::assertNotSame($headers->nonce(), $headers->nonce());
    }
}
