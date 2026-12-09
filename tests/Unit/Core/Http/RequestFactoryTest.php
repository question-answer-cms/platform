<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Http\HttpRequestRejected;
use QuestionAnswer\Core\Http\RequestFactory;
use QuestionAnswer\Core\Http\RequestLimits;
use QuestionAnswer\Contracts\Http\Request;

#[CoversClass(RequestFactory::class)]
#[CoversClass(RequestLimits::class)]
#[CoversClass(HttpRequestRejected::class)]
final class RequestFactoryTest extends TestCase
{
    /**
     * @param list<string> $trustedHosts
     */
    private function factory(array $trustedHosts = ['example.com', 'www.example.com'], ?RequestLimits $limits = null): RequestFactory
    {
        return new RequestFactory($trustedHosts, $limits ?? new RequestLimits());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function server(array $overrides = []): array
    {
        return $overrides + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/questions/42?tab=answers',
            'HTTP_HOST' => 'example.com',
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_COOKIE' => 'session=abc123; theme=dark',
            'CONTENT_TYPE' => 'text/plain',
        ];
    }

    public function testBuildsARequestFromServerAndQueryArrays(): void
    {
        $request = $this->factory()->build(
            $this->server(),
            ['tab' => 'answers'],
            'raw-body'
        );

        self::assertSame('GET', $request->method);
        self::assertSame('/questions/42', $request->path);
        self::assertSame(['tab' => 'answers'], $request->query);
        self::assertSame('raw-body', $request->body);
        self::assertSame('https', $request->scheme);
        self::assertSame('example.com', $request->host);
        self::assertSame('203.0.113.7', $request->clientIp);
        self::assertSame('text/html', $request->header('Accept'));
        self::assertSame('text/plain', $request->header('content-type'));
        self::assertSame(['session' => 'abc123', 'theme' => 'dark'], $request->cookies);
    }

    public function testReadsTheLiveGlobalsThroughFromGlobals(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/submit';
        $_SERVER['HTTP_HOST'] = 'example.com';
        $_SERVER['HTTPS'] = 'off';
        $_GET = [];

        try {
            $request = $this->factory()->fromGlobals();

            self::assertSame('POST', $request->method);
            self::assertSame('/submit', $request->path);
            self::assertSame('http', $request->scheme);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_HOST'], $_SERVER['HTTPS']);
        }
    }

    public function testAcceptsAHostThatCarriesAPortOrATrailingDot(): void
    {
        // The trailing dot belongs to the hostname, so it comes before the port.
        $request = $this->factory()->build($this->server(['HTTP_HOST' => 'Example.COM.:8443']), [], '');

        self::assertSame('example.com', $request->host);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedHosts(): iterable
    {
        // The original normalisation stripped everything after the last colon, so this
        // first vector resolved to the trusted "example.com" while pointing at evil.com.
        yield 'userinfo after a port' => ['example.com:80@evil.com'];
        yield 'non-numeric port' => ['example.com:notaport'];
        yield 'trailing garbage after an IPv6 literal' => ['[::1]evil.com'];
        yield 'several trailing dots' => ['example.com...'];
        yield 'out-of-range port' => ['example.com:70000'];
        yield 'zero port' => ['example.com:0'];
        yield 'negative port' => ['example.com:-1'];
        yield 'two port separators' => ['example.com:80:90'];
        yield 'empty port' => ['example.com:'];
        yield 'leading dot' => ['.example.com'];
        yield 'underscore at the start' => ['_.example.com'];
    }

    #[DataProvider('malformedHosts')]
    public function testRefusesAMalformedHostEvenWhenItContainsATrustedName(string $host): void
    {
        $this->expectException(HttpRequestRejected::class);

        $this->factory()->build($this->server(['HTTP_HOST' => $host]), [], '');
    }

    public function testAcceptsAnIpv6LiteralWithAPort(): void
    {
        $request = $this->factory(['[::1]'])->build($this->server(['HTTP_HOST' => '[::1]:8080']), [], '');

        self::assertSame('[::1]', $request->host);
    }

    public function testRefusesAnIpv6LiteralWithTrailingGarbage(): void
    {
        $this->expectException(HttpRequestRejected::class);

        $this->factory(['[::1]'])->build($this->server(['HTTP_HOST' => '[::1]x']), [], '');
    }

    public function testRefusesAnUnknownHost(): void
    {
        $this->expectException(HttpRequestRejected::class);
        $this->expectExceptionMessage('not one of the configured hosts');

        $this->factory()->build($this->server(['HTTP_HOST' => 'attacker.example']), [], '');
    }

    public function testRefusesAMissingHost(): void
    {
        $server = $this->server();
        unset($server['HTTP_HOST']);

        $this->expectException(HttpRequestRejected::class);
        $this->expectExceptionMessage('no Host header');

        $this->factory()->build($server, [], '');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function injectingHosts(): iterable
    {
        yield 'CRLF' => ["example.com\r\nX-Injected: 1"];
        yield 'bare newline' => ["example.com\nX-Injected: 1"];
        yield 'space' => ['example.com evil.com'];
        yield 'null byte' => ["example.com\x00"];
    }

    #[DataProvider('injectingHosts')]
    public function testRefusesAHostHeaderCarryingControlBytes(string $host): void
    {
        $this->expectException(HttpRequestRejected::class);

        $this->factory()->build($this->server(['HTTP_HOST' => $host]), [], '');
    }

    public function testRefusesTooManyHeaderFields(): void
    {
        $server = $this->server();

        for ($i = 0; $i < 10; $i++) {
            $server['HTTP_X_FILLER_' . $i] = 'value';
        }

        $this->expectException(HttpRequestRejected::class);
        $this->expectExceptionMessage('Too many header fields');

        $this->factory(limits: new RequestLimits(maxHeaders: 5))->build($server, [], '');
    }

    public function testRefusesAnOverlongUri(): void
    {
        $this->expectException(HttpRequestRejected::class);

        try {
            $this->factory(limits: new RequestLimits(maxUriLength: 10))->build($this->server(), [], '');
        } catch (HttpRequestRejected $rejected) {
            self::assertSame(414, $rejected->status);

            throw $rejected;
        }
    }

    public function testRefusesAnOversizedBody(): void
    {
        $this->expectException(HttpRequestRejected::class);

        try {
            $this->factory(limits: new RequestLimits(maxBodyBytes: 16))->build($this->server(), [], str_repeat('a', 17));
        } catch (HttpRequestRejected $rejected) {
            self::assertSame(413, $rejected->status);

            throw $rejected;
        }
    }

    public function testRefusesAPathThatIsNotRootRelative(): void
    {
        $this->expectException(HttpRequestRejected::class);

        $this->factory()->build($this->server(['REQUEST_URI' => 'questions/42']), [], '');
    }

    public function testRefusesControlCharactersInThePath(): void
    {
        $this->expectException(HttpRequestRejected::class);

        $this->factory()->build($this->server(['REQUEST_URI' => "/a\x01b"]), [], '');
    }

    public function testIgnoresAForwardedForHeaderWhenResolvingTheClientIp(): void
    {
        $request = $this->factory()->build(
            $this->server(['HTTP_X_FORWARDED_FOR' => '198.51.100.9']),
            [],
            ''
        );

        self::assertSame('203.0.113.7', $request->clientIp, 'a forwarding header must not spoof the client address');
        self::assertSame('198.51.100.9', $request->header('X-Forwarded-For'), 'but it is still visible as a header');
    }

    public function testAnEmptyTrustedHostListFailsClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RequestFactory([]);
    }

    public function testADeclaredOversizeBodyIsRefusedBeforeReadingTheStream(): void
    {
        // The declared length is the client's claim, but a header-only refusal stops the
        // common oversized POST from ever being buffered.
        $_SERVER['CONTENT_LENGTH'] = '999999999';
        $_SERVER['HTTP_HOST'] = 'example.com';

        try {
            $this->expectException(HttpRequestRejected::class);
            $this->expectExceptionMessage('too large');

            $this->factory(limits: new RequestLimits(maxBodyBytes: 16))->fromGlobals();
        } finally {
            unset($_SERVER['CONTENT_LENGTH'], $_SERVER['HTTP_HOST']);
        }
    }

    public function testTheFactoryDoesNotTrustAForwardedProtocolHeader(): void
    {
        $request = $this->factory()->build(
            $this->server(['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https']),
            [],
            ''
        );

        self::assertSame('http', $request->scheme);
    }
}
