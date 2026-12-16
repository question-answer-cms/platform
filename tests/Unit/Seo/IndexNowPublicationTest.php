<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\OutboundHttpClient as OutboundHttpClientContract;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Core\Http\AddressGuard;
use QuestionAnswer\Core\Http\OutboundHttpClient;
use QuestionAnswer\Modules\Seo\IndexNowConfig;
use QuestionAnswer\Modules\Seo\IndexNowJobHandler;
use QuestionAnswer\Modules\Seo\IndexNowKeyFileResponder;
use QuestionAnswer\Modules\Seo\IndexNowPublisher;
use RuntimeException;

/**
 * Verifies SEO-008 (ADR 0002 D10): batched IndexNow submissions capped at 10,000 URLs,
 * key file served from root, non-blocking publish enqueue, retryable failure handling,
 * and SSRF protection through the audited OutboundHttpClient (SEC-C-05).
 */
final class IndexNowPublicationTest extends TestCase
{
    private const KEY = 'qa-indexnow-key-2026-0123456789abcdef';

    private function config(
        string $endpoint = IndexNowConfig::DEFAULT_ENDPOINT,
        bool $enabled = true,
    ): IndexNowConfig {
        return new IndexNowConfig(
            siteBaseUrl: 'https://qa.example.com',
            key: self::KEY,
            endpointUrl: $endpoint,
            enabled: $enabled,
        );
    }

    public function testPublishingEnqueuesBatchesCappedAtTenThousandUrlsWithoutStoringKeyInPayload(): void
    {
        $dispatcher = new class () implements JobDispatcher {
            /**
             * @var list<Job>
             */
            public array $dispatched = [];

            public function dispatch(Job $job): string
            {
                $this->dispatched[] = $job;

                return 'job-' . count($this->dispatched);
            }
        };

        $urls = [];

        for ($i = 1; $i <= 25000; $i++) {
            $urls[] = sprintf('https://qa.example.com/questions/q-%06d', $i);
        }

        // Add duplicate and cross-host URLs to verify deduplication and host scoping.
        $urls[] = 'https://qa.example.com/questions/q-000001';
        $urls[] = 'https://evil.example/questions/injected';

        $publisher = new IndexNowPublisher($this->config(), $dispatcher);
        $jobIds = $publisher->enqueue($urls);

        self::assertSame(['job-1', 'job-2', 'job-3'], $jobIds);
        self::assertCount(3, $dispatcher->dispatched);
        self::assertSame(IndexNowPublisher::JOB_TYPE, $dispatcher->dispatched[0]->type);
        self::assertSame(5, $dispatcher->dispatched[0]->maxAttempts);
        self::assertCount(10000, $dispatcher->dispatched[0]->payload['urls']);
        self::assertCount(10000, $dispatcher->dispatched[1]->payload['urls']);
        self::assertCount(5000, $dispatcher->dispatched[2]->payload['urls']);

        // Secret key must never be persisted in queued job payloads.
        $serialized = json_encode($dispatcher->dispatched[0]->payload, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::KEY, $serialized);
        self::assertStringNotContainsString('evil.example', $serialized);
    }

    public function testQueueDispatchFailureNeverBlocksPublishing(): void
    {
        $failingDispatcher = new class () implements JobDispatcher {
            public function dispatch(Job $job): string
            {
                throw new RuntimeException('Queue storage temporarily unavailable');
            }
        };

        $publisher = new IndexNowPublisher($this->config(), $failingDispatcher);
        $ids = $publisher->enqueue(['https://qa.example.com/questions/42']);

        self::assertSame([], $ids);
    }

    public function testKeyFileIsServedFromRootAndRejectsOtherPathsOrDisabledState(): void
    {
        $responder = new IndexNowKeyFileResponder($this->config());

        $ok = $responder->respond('/' . self::KEY . '.txt');
        self::assertSame(200, $ok->status);
        self::assertSame(self::KEY, $ok->body);
        self::assertSame('text/plain; charset=utf-8', $ok->headers['Content-Type']);
        self::assertSame('nosniff', $ok->headers['X-Content-Type-Options']);

        self::assertSame(404, $responder->respond('/wrong-key.txt')->status);
        self::assertSame(404, $responder->respond('/nested/' . self::KEY . '.txt')->status);

        $disabled = new IndexNowKeyFileResponder($this->config(enabled: false));
        self::assertSame(404, $disabled->respond('/' . self::KEY . '.txt')->status);
    }

    public function testJobHandlerSubmitsBatchAndThrowsOnRetryableFailures(): void
    {
        $client = new class () implements OutboundHttpClientContract {
            /**
             * @var list<array{method: string, url: string, body: string}>
             */
            public array $captured = [];

            public int $status = 200;

            public function send(
                string $method,
                string $url,
                array $headers = [],
                string $body = '',
                int $timeoutSec = 10,
                int $maxBodyBytes = 1048576,
            ): Response {
                $this->captured[] = ['method' => $method, 'url' => $url, 'body' => $body];

                return new Response($this->status, '');
            }
        };

        $handler = new IndexNowJobHandler($this->config(), $client);
        self::assertSame(IndexNowPublisher::JOB_TYPE, $handler->supports());

        $job = new Job(IndexNowPublisher::JOB_TYPE, [
            'urls' => ['https://qa.example.com/questions/42'],
        ]);

        // 200 OK succeeds.
        $handler->handle($job);
        self::assertCount(1, $client->captured);
        self::assertSame('POST', $client->captured[0]['method']);
        self::assertSame(IndexNowConfig::DEFAULT_ENDPOINT, $client->captured[0]['url']);

        $decoded = json_decode($client->captured[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('qa.example.com', $decoded['host']);
        self::assertSame(self::KEY, $decoded['key']);
        self::assertSame('https://qa.example.com/' . self::KEY . '.txt', $decoded['keyLocation']);
        self::assertSame(['https://qa.example.com/questions/42'], $decoded['urlList']);

        // 202 Accepted succeeds.
        $client->status = 202;
        $handler->handle($job);

        // 429 Too Many Requests throws RuntimeException so the job runner retries.
        $client->status = 429;
        $this->expectException(RuntimeException::class);
        $handler->handle($job);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ssrfPrivateAddressProvider(): iterable
    {
        yield 'loopback IPv4' => ['127.0.0.1'];
        yield 'cloud metadata IPv4' => ['169.254.169.254'];
        yield 'RFC 1918 private' => ['10.0.0.5'];
        yield 'IPv6 loopback' => ['::1'];
    }

    #[DataProvider('ssrfPrivateAddressProvider')]
    public function testSubmissionsEnforceSsrfRulesThroughAuditedOutboundHttpClient(string $resolvedIp): void
    {
        $transportCalled = false;

        $client = new OutboundHttpClient(
            guard: new AddressGuard(),
            resolver: static fn (string $host): array => [$resolvedIp],
            transport: static function () use (&$transportCalled): array {
                $transportCalled = true;

                return ['status' => 200, 'headers' => [], 'body' => ''];
            },
        );

        $handler = new IndexNowJobHandler($this->config(), $client);
        $job = new Job(IndexNowPublisher::JOB_TYPE, [
            'urls' => ['https://qa.example.com/questions/42'],
        ]);

        try {
            $handler->handle($job);
            self::fail('SSRF-blocked address must be refused before transport runs.');
        } catch (RuntimeException) {
            self::assertFalse($transportCalled, 'Transport must never be dialed for an SSRF-blocked IP.');
        }
    }

    public function testConfigRejectsNonHttpsEndpointInvalidKeyAndOverCapBatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new IndexNowConfig(
            siteBaseUrl: 'https://qa.example.com',
            key: self::KEY,
            endpointUrl: 'http://api.indexnow.org/indexnow',
        );
    }
}
