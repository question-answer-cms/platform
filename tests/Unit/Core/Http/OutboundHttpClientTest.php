<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\OutboundHttpClient as OutboundHttpClientContract;
use QuestionAnswer\Core\Http\AddressGuard;
use QuestionAnswer\Core\Http\OutboundHttpClient;
use QuestionAnswer\Core\Http\UnsafeDestination;
use RuntimeException;

#[CoversClass(OutboundHttpClient::class)]
final class OutboundHttpClientTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $addresses = ['93.184.216.34'];

    /**
     * @var list<array{method: string, ip: string, port: int, tls: bool, host: string, path: string}>
     */
    private array $calls = [];

    private int $resolverCalls = 0;

    /**
     * @param array<string, list<string>> $hostAddresses Host to addresses; falls back to $addresses.
     */
    private function client(
        array $hostAddresses = [],
        ?callable $respond = null,
        bool $allowHttp = false,
        int $maxRedirects = 3,
    ): OutboundHttpClient {
        $resolver = function (string $host) use ($hostAddresses): array {
            $this->resolverCalls++;

            return $hostAddresses[$host] ?? $this->addresses;
        };

        $transport = function (
            string $method,
            string $ip,
            int $port,
            bool $tls,
            string $host,
            string $path,
            array $headers,
            string $body,
            int $timeoutSec,
        ) use ($respond): array {
            $this->calls[] = compact('method', 'ip', 'port', 'tls', 'host', 'path');

            if ($respond !== null) {
                /** @var array{status: int, headers: array<string, string>, body: string} $result */
                $result = $respond($ip, $host, $path);

                return $result;
            }

            return ['status' => 200, 'headers' => ['content-type' => 'text/plain'], 'body' => 'ok'];
        };

        // Bind the closures to this test instance so $this->calls is populated.
        $resolverBound = ($resolver)->bindTo($this);
        $transportBound = ($transport)->bindTo($this);

        return new OutboundHttpClient(
            new AddressGuard(),
            $resolverBound,
            $transportBound,
            $maxRedirects,
            $allowHttp,
        );
    }

    public function testItImplementsTheContract(): void
    {
        self::assertInstanceOf(OutboundHttpClientContract::class, $this->client());
    }

    public function testItConnectsToTheValidatedAddressNotTheHostname(): void
    {
        $response = $this->client()->send('GET', 'https://example.com/page?x=1');

        self::assertSame(200, $response->status);
        self::assertSame('ok', $response->body);
        self::assertCount(1, $this->calls);
        self::assertSame('93.184.216.34', $this->calls[0]['ip'], 'the socket goes to the checked address');
        self::assertSame('example.com', $this->calls[0]['host']);
        self::assertSame('/page?x=1', $this->calls[0]['path']);
        self::assertTrue($this->calls[0]['tls']);
        self::assertSame(443, $this->calls[0]['port']);
    }

    public function testTheHostIsResolvedOncePerHop(): void
    {
        $this->client()->send('GET', 'https://example.com/');

        self::assertSame(1, $this->resolverCalls, 'a second lookup is the rebinding window');
    }

    public function testHttpIsRefusedByDefault(): void
    {
        $this->expectException(UnsafeDestination::class);

        $this->client()->send('GET', 'http://example.com/');
    }

    public function testHttpIsAllowedWhenExplicitlyPermitted(): void
    {
        $response = $this->client(allowHttp: true)->send('GET', 'http://example.com/');

        self::assertSame(200, $response->status);
        self::assertFalse($this->calls[0]['tls']);
        self::assertSame(80, $this->calls[0]['port']);
    }

    public function testTheMetadataAddressIsRefused(): void
    {
        $this->addresses = ['169.254.169.254'];

        $this->expectException(UnsafeDestination::class);

        $this->client()->send('GET', 'https://metadata.attacker.example/');
    }

    public function testAPrivateAddressIsRefused(): void
    {
        $this->addresses = ['10.0.0.5'];

        $this->expectException(UnsafeDestination::class);

        $this->client()->send('GET', 'https://internal.attacker.example/');
    }

    public function testAMappedMetadataAddressIsRefused(): void
    {
        $this->addresses = ['::ffff:169.254.169.254'];

        $this->expectException(UnsafeDestination::class);

        $this->client()->send('GET', 'https://mapped.attacker.example/');
    }

    public function testOnePrivateAddressAmongPublicOnesRefusesTheWholeHost(): void
    {
        $this->addresses = ['93.184.216.34', '169.254.169.254'];

        $this->expectException(UnsafeDestination::class);

        $this->client()->send('GET', 'https://rebind.attacker.example/');
    }

    public function testARedirectPivotToMetadataIsRefused(): void
    {
        $client = $this->client(
            ['public.example' => ['93.184.216.34'], 'metadata.attacker.example' => ['169.254.169.254']],
            static fn (string $ip, string $host): array => $host === 'public.example'
                ? ['status' => 302, 'headers' => ['location' => 'https://metadata.attacker.example/latest'], 'body' => '']
                : ['status' => 200, 'headers' => [], 'body' => 'secret'],
        );

        try {
            $client->send('GET', 'https://public.example/');
            self::fail('the redirect hop must be validated');
        } catch (UnsafeDestination) {
            self::assertCount(1, $this->calls, 'the second hop was refused before any connection');
        }
    }

    public function testARelativeRedirectIsFollowed(): void
    {
        $client = $this->client(
            [],
            static fn (string $ip, string $host, string $path): array => $path === '/start'
                ? ['status' => 302, 'headers' => ['location' => '/next'], 'body' => '']
                : ['status' => 200, 'headers' => [], 'body' => 'arrived'],
        );

        $response = $client->send('GET', 'https://example.com/start');

        self::assertSame('arrived', $response->body);
        self::assertSame('/next', $this->calls[1]['path']);
    }

    public function testTheRedirectLimitIsEnforced(): void
    {
        $client = $this->client(
            respond: static fn (): array => ['status' => 302, 'headers' => ['location' => '/again'], 'body' => ''],
            maxRedirects: 2,
        );

        $this->expectException(RuntimeException::class);

        $client->send('GET', 'https://example.com/');
    }

    public function testTheResponseSizeLimitIsEnforced(): void
    {
        $client = $this->client(
            [],
            static fn (): array => ['status' => 200, 'headers' => [], 'body' => str_repeat('x', 2048)],
        );

        $this->expectException(RuntimeException::class);

        $client->send('GET', 'https://example.com/', maxBodyBytes: 1024);
    }

    public function testAnEmptyResolutionFails(): void
    {
        $this->addresses = [];

        $this->expectException(RuntimeException::class);

        $this->client()->send('GET', 'https://nowhere.example/');
    }

    public function testCredentialsInTheUrlAreRefused(): void
    {
        $this->expectException(RuntimeException::class);

        $this->client()->send('GET', 'https://user:pass@example.com/');
    }

    public function testARelativeUrlIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        $this->client()->send('GET', '/relative/path');
    }

    public function testTheTimeoutIsEnforced(): void
    {
        $addresses = ['93.184.216.34'];
        $client = new OutboundHttpClient(
            new AddressGuard(),
            static fn (string $host): array => $addresses,
            static function (): array {
                usleep(1_200_000);

                return ['status' => 200, 'headers' => [], 'body' => 'late'];
            },
        );

        $this->expectException(RuntimeException::class);

        $client->send('GET', 'https://slow.example/', timeoutSec: 1);
    }

    public function testTheResponseHeadersAndStatusAreReturned(): void
    {
        $client = $this->client(
            [],
            static fn (): array => [
                'status' => 201,
                'headers' => ['content-type' => 'application/json', 'etag' => '"abc"'],
                'body' => '{"ok":true}',
            ],
        );

        $response = $client->send('POST', 'https://example.com/api', ['content-type' => 'application/json'], '{}');

        self::assertSame(201, $response->status);
        self::assertSame('{"ok":true}', $response->body);
        self::assertSame('application/json', $response->headers['content-type']);
    }
}
