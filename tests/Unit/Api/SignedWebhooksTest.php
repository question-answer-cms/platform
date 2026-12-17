<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Modules\Api\ApiProblemException;
use QuestionAnswer\Modules\Api\WebhookService;
use QuestionAnswer\Modules\Api\WebhookSigner;
use QuestionAnswer\Modules\Api\WebhookSubscription;
use QuestionAnswer\Modules\Api\WebhookSubscriptionStore;
use RuntimeException;

/**
 * Positive and fail-closed negative tests for signed webhooks (API-005).
 */
final class SignedWebhooksTest extends TestCase
{
    public function testRegisterEncryptsSecretEnqueueCreatesJobAndDeliverySignsWithHmacSha256(): void
    {
        $store = $this->inMemoryStore();
        $secretBox = $this->inMemorySecretBox();
        /** @var list<Job> $queued */
        $queued = [];
        $dispatcher = $this->recordingDispatcher($queued);
        /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> $sent */
        $sent = [];
        $httpClient = $this->stubHttpClient($sent, static fn (): Response => new Response(200, '{"ok":true}'));
        $audit = $this->recordingAudit();

        $service = new WebhookService($store, $secretBox, $dispatcher, $httpClient, $audit);
        $now = 1_800_000_000;
        $plaintextSecret = str_repeat('a', 24);

        $subscription = $service->register(
            actor: $this->adminActor($now + 300),
            id: 'hook-1',
            url: 'https://hooks.example.org/qa-events',
            events: [
                WebhookSubscription::EVENT_PUBLISH,
                WebhookSubscription::EVENT_ANSWER,
                WebhookSubscription::EVENT_MODERATION,
            ],
            secret: $plaintextSecret,
            now: $now,
        );

        self::assertNotSame($plaintextSecret, $subscription->encryptedSecret);
        self::assertStringNotContainsString($plaintextSecret, $subscription->encryptedSecret);

        $jobIds = $service->enqueueEvent(
            WebhookSubscription::EVENT_PUBLISH,
            ['questionId' => 'q-42', 'locale' => 'en'],
            $now,
            'whd_fixed_1',
        );
        self::assertCount(1, $jobIds);
        self::assertCount(1, $queued);
        self::assertSame(WebhookService::JOB_TYPE, $queued[0]->type);
        self::assertStringNotContainsString($plaintextSecret, json_encode($queued[0]->payload, JSON_THROW_ON_ERROR));

        $result = $service->deliverJob($queued[0], $now + 5);
        self::assertTrue($result['delivered']);
        self::assertSame(200, $result['status']);
        self::assertFalse($result['retried']);
        self::assertCount(1, $sent);

        $delivered = $sent[0];
        self::assertSame('POST', $delivered['method']);
        self::assertSame('https://hooks.example.org/qa-events', $delivered['url']);

        $signer = new WebhookSigner();
        $sigHeader = $delivered['headers'][WebhookSigner::HEADER_SIGNATURE] ?? '';
        self::assertTrue($signer->verify($plaintextSecret, $sigHeader, $delivered['body'], $now + 10));
    }

    public function testReplayWindowAndTamperedSignatureFailClosed(): void
    {
        $signer = new WebhookSigner();
        $secret = str_repeat('b', 24);
        $timestamp = 1_800_000_000;
        $body = '{"event":"answer.created","data":{"id":"a-1"}}';

        $header = $signer->sign($secret, $timestamp, $body);

        // Within 300-second replay window
        self::assertTrue($signer->verify($secret, $header, $body, $timestamp + 300));
        self::assertTrue($signer->verify($secret, $header, $body, $timestamp - 300));

        // Outside 300-second replay window (expired or far future)
        self::assertFalse($signer->verify($secret, $header, $body, $timestamp + 301));
        self::assertFalse($signer->verify($secret, $header, $body, $timestamp - 301));

        // Tampered body, wrong secret, malformed header
        self::assertFalse($signer->verify($secret, $header, $body . ' ', $timestamp));
        self::assertFalse($signer->verify(str_repeat('z', 24), $header, $body, $timestamp));
        self::assertFalse($signer->verify($secret, 'v1=deadbeef', $body, $timestamp));
    }

    public function testFailClosedRejectsPrivateAddressTargetsAtRegistrationAndDelivery(): void
    {
        $store = $this->inMemoryStore();
        $secretBox = $this->inMemorySecretBox();
        /** @var list<Job> $queued */
        $queued = [];
        $sent = [];
        $httpClient = $this->stubHttpClient(
            $sent,
            static function (): Response {
                throw new RuntimeException('Outbound request blocked: resolved to private IP 10.0.0.5 (SSRF).');
            },
        );

        $service = new WebhookService($store, $secretBox, $this->recordingDispatcher($queued), $httpClient);
        $now = 1_800_000_000;
        $admin = $this->adminActor($now + 300);

        $privateTargets = [
            'https://127.0.0.1/hook',
            'https://10.0.0.5/hook',
            'https://169.254.169.254/latest/meta-data/',
            'https://100.64.0.1/hook',
            'https://[::1]/hook',
            'https://localhost/hook',
            'http://hooks.example.org/insecure',
        ];

        foreach ($privateTargets as $badUrl) {
            try {
                $service->register($admin, 'hook-bad', $badUrl, [WebhookSubscription::EVENT_PUBLISH], str_repeat('c', 24), $now);
                self::fail(sprintf('Expected private/insecure target "%s" to be rejected.', $badUrl));
            } catch (ApiProblemException $e) {
                self::assertSame(422, $e->problem->status);
            }
        }

        // DNS-rebinding defense at delivery time via OutboundHttpClient SSRF exception -> blocked, never retried
        $service->register(
            $admin,
            'hook-rebind',
            'https://rebind.example.org/hook',
            [WebhookSubscription::EVENT_MODERATION],
            str_repeat('c', 24),
            $now,
        );
        $service->enqueueEvent(WebhookSubscription::EVENT_MODERATION, ['action' => 'hide'], $now);
        $delivery = $service->deliverJob($queued[0], $now + 1);

        self::assertFalse($delivery['delivered']);
        self::assertTrue($delivery['blocked']);
        self::assertFalse($delivery['retried']);
        self::assertCount(1, $queued, 'SSRF-blocked delivery must not schedule a retry.');
    }

    public function testRetriesWithExponentialBackoffAndStopsAtMaxAttempts(): void
    {
        $store = $this->inMemoryStore();
        $secretBox = $this->inMemorySecretBox();
        /** @var list<Job> $queued */
        $queued = [];
        $sent = [];
        $httpClient = $this->stubHttpClient($sent, static fn (): Response => new Response(503, 'Unavailable'));
        $service = new WebhookService($store, $secretBox, $this->recordingDispatcher($queued), $httpClient);
        $now = 1_800_000_000;

        $service->register(
            $this->adminActor($now + 300),
            'hook-retry',
            'https://hooks.example.org/retry',
            [WebhookSubscription::EVENT_ANSWER],
            str_repeat('d', 24),
            $now,
        );

        $service->enqueueEvent(WebhookSubscription::EVENT_ANSWER, ['answerId' => 'a-7'], $now);

        // Attempt 1 fails -> schedules attempt 2 with 30s backoff
        $attempt1 = $service->deliverJob($queued[0], $now + 1);
        self::assertFalse($attempt1['delivered']);
        self::assertTrue($attempt1['retried']);
        self::assertSame(503, $attempt1['status']);
        self::assertCount(2, $queued);
        self::assertSame(2, $queued[1]->payload['attempt']);
        self::assertSame(30, $queued[1]->delaySec);

        // Attempt 2 fails -> schedules attempt 3 with 60s backoff
        $attempt2 = $service->deliverJob($queued[1], $now + 31);
        self::assertTrue($attempt2['retried']);
        self::assertSame(3, $queued[2]->payload['attempt']);
        self::assertSame(60, $queued[2]->delaySec);

        // Final attempt (5 of 5) fails -> no more retries scheduled
        $finalJob = new Job(
            type: WebhookService::JOB_TYPE,
            payload: array_merge($queued[0]->payload, ['attempt' => 5]),
            maxAttempts: 5,
        );
        $beforeCount = count($queued);
        $attempt5 = $service->deliverJob($finalJob, $now + 500);
        self::assertFalse($attempt5['delivered']);
        self::assertFalse($attempt5['retried']);
        self::assertCount($beforeCount, $queued);
    }

    public function testFailClosedRejectsNonAdminOrExpiredStepUpRegistration(): void
    {
        $sent = [];
        $queued = [];
        $service = new WebhookService(
            $this->inMemoryStore(),
            $this->inMemorySecretBox(),
            $this->recordingDispatcher($queued),
            $this->stubHttpClient($sent, static fn (): Response => new Response(200)),
        );
        $now = 1_800_000_000;

        $member = new Actor(userId: 'member-1', state: Actor::STATE_AUTHENTICATED, roles: ['member'], sudoUntil: $now + 300);
        try {
            $service->register($member, 'hook-m', 'https://hooks.example.org/m', [WebhookSubscription::EVENT_PUBLISH], str_repeat('e', 24), $now);
            self::fail('Non-admin must be refused.');
        } catch (ApiProblemException $e) {
            self::assertSame(403, $e->problem->status);
        }

        $expiredSudoAdmin = $this->adminActor($now - 1);
        try {
            $service->register($expiredSudoAdmin, 'hook-a', 'https://hooks.example.org/a', [WebhookSubscription::EVENT_PUBLISH], str_repeat('e', 24), $now);
            self::fail('Admin with expired step-up must be refused.');
        } catch (ApiProblemException $e) {
            self::assertSame(403, $e->problem->status);
        }
    }

    private function adminActor(int $sudoUntil): Actor
    {
        return new Actor(
            userId: 'admin-1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $sudoUntil,
        );
    }

    private function inMemoryStore(): WebhookSubscriptionStore
    {
        return new class () implements WebhookSubscriptionStore {
            /** @var array<string, WebhookSubscription> */
            private array $items = [];

            public function find(string $id): ?WebhookSubscription
            {
                return $this->items[$id] ?? null;
            }

            public function forEvent(string $event): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (WebhookSubscription $sub): bool => in_array($event, $sub->events, true)
                ));
            }

            public function save(WebhookSubscription $subscription): void
            {
                $this->items[$subscription->id] = $subscription;
            }

            public function delete(string $id): void
            {
                unset($this->items[$id]);
            }
        };
    }

    private function inMemorySecretBox(): SecretBox
    {
        return new class () implements SecretBox {
            public function encrypt(string $plaintext, string $associatedData): string
            {
                $mac = hash_hmac('sha256', $associatedData . "\0" . $plaintext, 'test-key-only');

                return 'v1:' . base64_encode($associatedData . "\0" . $plaintext) . ':' . $mac;
            }

            public function decrypt(string $envelope, string $associatedData): string
            {
                $parts = explode(':', $envelope, 3);
                if (count($parts) !== 3 || $parts[0] !== 'v1') {
                    throw new RuntimeException('Invalid envelope.');
                }

                $decoded = base64_decode($parts[1], true);
                if ($decoded === false) {
                    throw new RuntimeException('Invalid base64.');
                }

                $prefix = $associatedData . "\0";
                if (!str_starts_with($decoded, $prefix)) {
                    throw new RuntimeException('AAD mismatch.');
                }

                $plaintext = substr($decoded, strlen($prefix));
                $expected = hash_hmac('sha256', $decoded, 'test-key-only');
                if (!hash_equals($expected, $parts[2])) {
                    throw new RuntimeException('MAC verification failed.');
                }

                return $plaintext;
            }

            public function needsReencrypt(string $envelope): bool
            {
                return false;
            }
        };
    }

    /**
     * @param list<Job> $queued
     */
    private function recordingDispatcher(array &$queued): JobDispatcher
    {
        return new class ($queued) implements JobDispatcher {
            /**
             * @param list<Job> $queued
             */
            public function __construct(private array &$queued)
            {
            }

            public function dispatch(Job $job): string
            {
                $this->queued[] = $job;

                return 'job-' . count($this->queued);
            }
        };
    }

    /**
     * @param list<array{method: string, url: string, headers: array<string, string>, body: string}> $sent
     * @param callable(string, string, array<string, string>, string): Response                      $responder
     */
    private function stubHttpClient(array &$sent, callable $responder): OutboundHttpClient
    {
        return new class ($sent, $responder) implements OutboundHttpClient {
            /**
             * @param list<array{method: string, url: string, headers: array<string, string>, body: string}> $sent
             * @param callable(string, string, array<string, string>, string): Response                      $responder
             */
            public function __construct(
                private array &$sent,
                private readonly mixed $responder,
            ) {
            }

            public function send(
                string $method,
                string $url,
                array $headers = [],
                string $body = '',
                int $timeoutSec = 10,
                int $maxBodyBytes = 1048576,
            ): Response {
                $this->sent[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body' => $body,
                ];

                return ($this->responder)($method, $url, $headers, $body);
            }
        };
    }

    private function recordingAudit(): AuditLogger
    {
        return new class () implements AuditLogger {
            /** @var list<array<string, mixed>> */
            public array $events = [];

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                $this->events[] = [
                    'action' => $action,
                    'actorUserId' => $actorUserId,
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                    'outcome' => $outcome,
                    'metadata' => $metadata,
                ];
            }
        };
    }
}
