<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Modules\Api\ApiV1JsonResponder;
use QuestionAnswer\Modules\Api\IdempotencyRecord;
use QuestionAnswer\Modules\Api\IdempotencyStore;
use QuestionAnswer\Modules\Api\MutationIdempotencyMiddleware;

/**
 * Positive and fail-closed negative tests for POST/PATCH mutation idempotency (API-004).
 */
final class MutationIdempotencyTest extends TestCase
{
    public function testPostRetryWithSameKeyAndBodyReplaysOriginalResponseWithoutReExecuting(): void
    {
        $store = $this->inMemoryStore();
        $middleware = new MutationIdempotencyMiddleware($store);
        $now = 1_800_000_000;
        $calls = 0;

        $body = json_encode(['title' => 'How to cache?', 'locale' => 'en'], JSON_THROW_ON_ERROR);
        $request = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'req-post-0001'],
            body: $body,
            attributes: ['actor' => $this->actor('user-1')],
        );

        $handler = static function () use (&$calls): Response {
            $calls++;

            return (new ApiV1JsonResponder())->json(['data' => ['id' => 'q-100', 'attempt' => $calls]], 201);
        };

        $first = $middleware->handle($request, $handler, $now);
        self::assertSame(201, $first->status);
        self::assertSame(1, $calls);
        self::assertArrayNotHasKey('Idempotency-Replayed', $first->headers);

        $replay = $middleware->handle($request, $handler, $now + 60);
        self::assertSame(201, $replay->status);
        self::assertSame(1, $calls);
        self::assertSame($first->body, $replay->body);
        self::assertSame('true', $replay->headers['Idempotency-Replayed'] ?? null);
    }

    public function testPatchRetryWithSameKeyAndBodyReplaysOriginalResponse(): void
    {
        $middleware = new MutationIdempotencyMiddleware($this->inMemoryStore());
        $now = 1_800_000_000;
        $calls = 0;

        $request = new Request(
            method: 'PATCH',
            path: '/api/v1/questions/q-100',
            headers: ['idempotency-key' => 'req-patch-0001'],
            body: json_encode(['title' => 'Updated title', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            attributes: ['actor' => $this->actor('user-1')],
        );

        $handler = static function () use (&$calls): Response {
            $calls++;

            return (new ApiV1JsonResponder())->json(['data' => ['id' => 'q-100', 'rev' => $calls]], 200);
        };

        $first = $middleware->handle($request, $handler, $now);
        $second = $middleware->handle($request, $handler, $now + 120);

        self::assertSame(200, $first->status);
        self::assertSame(200, $second->status);
        self::assertSame(1, $calls);
        self::assertSame($first->body, $second->body);
        self::assertSame('true', $second->headers['Idempotency-Replayed'] ?? null);
    }

    public function testFailClosedRetryWithSameKeyAndDifferentBodyReturns422Conflict(): void
    {
        $middleware = new MutationIdempotencyMiddleware($this->inMemoryStore());
        $now = 1_800_000_000;
        $calls = 0;

        $firstRequest = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'req-conflict-01'],
            body: json_encode(['title' => 'Original', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            attributes: ['actor' => $this->actor('user-1')],
        );

        $differentBodyRequest = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'req-conflict-01'],
            body: json_encode(['title' => 'Tampered payload', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            attributes: ['actor' => $this->actor('user-1')],
        );

        $handler = static function () use (&$calls): Response {
            $calls++;

            return (new ApiV1JsonResponder())->json(['data' => ['id' => 'q-1']], 201);
        };

        $middleware->handle($firstRequest, $handler, $now);
        $conflict = $middleware->handle($differentBodyRequest, $handler, $now + 30);

        self::assertSame(1, $calls);
        self::assertSame(422, $conflict->status);
        self::assertSame('application/problem+json; charset=utf-8', $conflict->headers['Content-Type'] ?? null);

        /** @var array<string, mixed> $problem */
        $problem = json_decode($conflict->body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(422, $problem['status']);
        self::assertSame('Idempotency Key Conflict', $problem['title']);
    }

    public function testKeysExpireAfter24Hours(): void
    {
        $store = $this->inMemoryStore();
        $middleware = new MutationIdempotencyMiddleware($store);
        $now = 1_800_000_000;
        $calls = 0;

        $firstRequest = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'req-expiry-0001'],
            body: json_encode(['title' => 'Day 1', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            attributes: ['actor' => $this->actor('user-1')],
        );

        $secondDayRequest = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'req-expiry-0001'],
            body: json_encode(['title' => 'Day 2', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            attributes: ['actor' => $this->actor('user-1')],
        );

        $handler = static function () use (&$calls): Response {
            $calls++;

            return (new ApiV1JsonResponder())->json(['data' => ['attempt' => $calls]], 201);
        };

        $middleware->handle($firstRequest, $handler, $now);

        // One second before 24h expiry -> still conflicts
        $stillActive = $middleware->handle($secondDayRequest, $handler, $now + 86399);
        self::assertSame(422, $stillActive->status);
        self::assertSame(1, $calls);

        // At 24h expiry -> expired record replaced and handler executes fresh
        $afterExpiry = $middleware->handle($secondDayRequest, $handler, $now + 86400);
        self::assertSame(201, $afterExpiry->status);
        self::assertSame(2, $calls);
        self::assertSame(0, $store->purgeExpired($now + 86400));
        self::assertSame(1, $store->purgeExpired($now + 86400 + 86400));
    }

    public function testFailClosedCrossActorIsolationPreventsResponseLeakage(): void
    {
        $middleware = new MutationIdempotencyMiddleware($this->inMemoryStore());
        $now = 1_800_000_000;
        $calls = 0;

        $body = json_encode(['title' => 'Shared text', 'locale' => 'en'], JSON_THROW_ON_ERROR);
        $actorA = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'shared-key-0001'],
            body: $body,
            attributes: ['actor' => $this->actor('user-a')],
        );
        $actorB = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'shared-key-0001'],
            body: $body,
            attributes: ['actor' => $this->actor('user-b')],
        );

        $handler = static function (Request $req) use (&$calls): Response {
            $calls++;
            $actor = $req->attribute('actor');
            $uid = $actor instanceof Actor ? $actor->userId : 'none';

            return (new ApiV1JsonResponder())->json(['data' => ['owner' => $uid]], 201);
        };

        $respA = $middleware->handle($actorA, $handler, $now);
        $respB = $middleware->handle($actorB, $handler, $now + 5);

        self::assertSame(2, $calls);
        self::assertStringContainsString('user-a', $respA->body);
        self::assertStringContainsString('user-b', $respB->body);
        self::assertArrayNotHasKey('Idempotency-Replayed', $respB->headers);
    }

    public function testFailClosedRejectsMalformedOrControlCharacterIdempotencyKeys(): void
    {
        $middleware = new MutationIdempotencyMiddleware($this->inMemoryStore());
        $calls = 0;

        $handler = static function () use (&$calls): Response {
            $calls++;

            return new Response(201);
        };

        $tooShort = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'short'],
            body: '{}',
        );
        $withSpaces = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'bad key with spaces'],
            body: '{}',
        );

        self::assertSame(400, $middleware->handle($tooShort, $handler)->status);
        self::assertSame(400, $middleware->handle($withSpaces, $handler)->status);
        self::assertSame(0, $calls);
    }

    public function testTransient5xxIsNotCachedAndGetPassesThrough(): void
    {
        $middleware = new MutationIdempotencyMiddleware($this->inMemoryStore());
        $now = 1_800_000_000;
        $calls = 0;

        $post = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'req-5xx-retry-01'],
            body: '{"title":"Retry me"}',
        );

        $first = $middleware->handle($post, static function () use (&$calls): Response {
            $calls++;

            return new Response(503, 'Service Unavailable');
        }, $now);

        $second = $middleware->handle($post, static function () use (&$calls): Response {
            $calls++;

            return (new ApiV1JsonResponder())->json(['data' => ['id' => 'q-9']], 201);
        }, $now + 5);

        self::assertSame(503, $first->status);
        self::assertSame(201, $second->status);
        self::assertSame(2, $calls);

        $get = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            headers: ['idempotency-key' => 'bad'],
        );
        $getResp = $middleware->handle($get, static fn (): Response => new Response(200, 'ok'), $now);
        self::assertSame(200, $getResp->status);
    }

    private function actor(string $userId): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    private function inMemoryStore(): IdempotencyStore
    {
        return new class () implements IdempotencyStore {
            /** @var array<string, IdempotencyRecord> */
            private array $records = [];

            public function find(string $scopeKey): ?IdempotencyRecord
            {
                return $this->records[$scopeKey] ?? null;
            }

            public function save(IdempotencyRecord $record): void
            {
                $this->records[$record->scopeKey] = $record;
            }

            public function delete(string $scopeKey): void
            {
                unset($this->records[$scopeKey]);
            }

            public function purgeExpired(int $now): int
            {
                $removed = 0;
                foreach ($this->records as $key => $record) {
                    if ($record->isExpired($now)) {
                        unset($this->records[$key]);
                        $removed++;
                    }
                }

                return $removed;
            }
        };
    }
}
