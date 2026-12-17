<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Modules\Api\ApiRouteDefinition;
use QuestionAnswer\Modules\Api\ApiScopeAndAuthMiddleware;
use QuestionAnswer\Modules\Api\ApiTokenRecord;
use QuestionAnswer\Modules\Api\ApiTokenService;
use QuestionAnswer\Modules\Api\ApiTokenStore;
use QuestionAnswer\Modules\Api\ApiV1RouteRegistry;
use RuntimeException;

/**
 * Verifies API-002: hashed expiring scoped API tokens, per-endpoint scope enforcement,
 * server-side object-level authorization (even with broad scopes), and RFC 9457 problem
 * documents for missing scope, expired token, revoked token, and foreign object access.
 */
final class ScopesAndErrorResponsesTest extends TestCase
{
    private int $now = 1797500000;

    /**
     * @var array<string, ApiTokenRecord>
     */
    private array $recordsByHash = [];

    protected function setUp(): void
    {
        $this->now = 1797500000;
        $this->recordsByHash = [];
    }

    private function createTokenService(): ApiTokenService
    {
        $save = function (ApiTokenRecord $record): void {
            $this->recordsByHash[$record->tokenHash] = $record;
        };
        $findByHash = fn (string $hash): ?ApiTokenRecord => $this->recordsByHash[$hash] ?? null;
        $revoke = function (string $tokenId, int $revokedAt): bool {
            foreach ($this->recordsByHash as $hash => $record) {
                if ($record->id === $tokenId) {
                    $this->recordsByHash[$hash] = new ApiTokenRecord(
                        id: $record->id,
                        userId: $record->userId,
                        tokenHash: $record->tokenHash,
                        scopes: $record->scopes,
                        roles: $record->roles,
                        expiresAt: $record->expiresAt,
                        revokedAt: $revokedAt,
                    );

                    return true;
                }
            }

            return false;
        };

        $store = new class ($save, $findByHash, $revoke) implements ApiTokenStore {
            /**
             * @param callable(ApiTokenRecord): void $save
             * @param callable(string): ?ApiTokenRecord $findByHash
             * @param callable(string, int): bool $revoke
             */
            public function __construct(
                private readonly mixed $save,
                private readonly mixed $findByHash,
                private readonly mixed $revoke,
            ) {
            }

            public function save(ApiTokenRecord $record): void
            {
                ($this->save)($record);
            }

            public function findByHash(string $tokenHash): ?ApiTokenRecord
            {
                return ($this->findByHash)($tokenHash);
            }

            public function revoke(string $tokenId, int $revokedAt): bool
            {
                return ($this->revoke)($tokenId, $revokedAt);
            }
        };

        return new ApiTokenService($store, fn (): int => $this->now);
    }

    private function createOwnershipAuthorizer(): Authorizer
    {
        return new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                if ($ability === 'listQuestions' || $ability === 'getQuestion') {
                    return true;
                }

                if ($ability === 'updateQuestion' && is_object($resource) && property_exists($resource, 'ownerId')) {
                    return $actor->userId === $resource->ownerId;
                }

                return false;
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
                if (!$this->allows($actor, $ability, $resource)) {
                    throw new RuntimeException('Forbidden.');
                }
            }
        };
    }

    private function createMiddleware(ApiTokenService $tokens): ApiScopeAndAuthMiddleware
    {
        $resolver = static function (ApiRouteDefinition $route, array $params): object|string {
            if (($params['id'] ?? null) === 'q-owned-by-u1') {
                return (object) ['id' => 'q-owned-by-u1', 'ownerId' => 'u-1'];
            }

            if (($params['id'] ?? null) === 'q-owned-by-u2') {
                return (object) ['id' => 'q-owned-by-u2', 'ownerId' => 'u-2'];
            }

            return $route->path;
        };

        return new ApiScopeAndAuthMiddleware($tokens, $this->createOwnershipAuthorizer(), $resolver);
    }

    /**
     * @return array<string, mixed>
     */
    private function assertProblemResponse(Response $response, int $expectedStatus, string $expectedType): array
    {
        self::assertSame($expectedStatus, $response->status);
        self::assertSame('application/problem+json; charset=utf-8', $response->headers['Content-Type'] ?? null);
        self::assertSame('no-store, private', $response->headers['Cache-Control'] ?? null);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);

        $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame($expectedType, $decoded['type'] ?? null);
        self::assertSame($expectedStatus, $decoded['status'] ?? null);
        self::assertIsString($decoded['title'] ?? null);
        self::assertIsString($decoded['detail'] ?? null);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testEveryApiV1RouteDeclaresNonEmptyRequiredScope(): void
    {
        foreach (ApiV1RouteRegistry::routes() as $route) {
            self::assertNotSame('', trim($route->requiredScope));
            self::assertStringContainsString(':', $route->requiredScope);
        }
    }

    public function testTokensAreStoredHashedOnlyAndNeverInPlaintext(): void
    {
        $tokens = $this->createTokenService();
        $issued = $tokens->issue('u-1', ['member'], ['questions:read'], 3600);

        self::assertNotSame($issued->plainTextToken, $issued->record->tokenHash);
        self::assertSame(hash('sha256', $issued->plainTextToken), $issued->record->tokenHash);
        self::assertArrayHasKey($issued->record->tokenHash, $this->recordsByHash);
        self::assertArrayNotHasKey($issued->plainTextToken, $this->recordsByHash);
    }

    public function testMissingScopeReturns403ProblemDocument(): void
    {
        $tokens = $this->createTokenService();
        $issued = $tokens->issue('u-1', ['member'], ['questions:read'], 3600);
        $middleware = $this->createMiddleware($tokens);
        $next = static fn (Request $req): Response => new Response(200, '{"ok":true}');

        $response = $middleware->process(
            new Request('PATCH', '/api/v1/questions/q-owned-by-u1', headers: [
                'authorization' => 'Bearer ' . $issued->plainTextToken,
            ]),
            $next,
        );

        $problem = $this->assertProblemResponse($response, 403, 'urn:question-answer:problem:insufficient-scope');
        self::assertSame('questions:write', $problem['required_scope'] ?? null);
    }

    public function testExpiredTokenReturns401ProblemDocument(): void
    {
        $tokens = $this->createTokenService();
        $issued = $tokens->issue('u-1', ['member'], ['questions:read'], 60);
        $middleware = $this->createMiddleware($tokens);
        $next = static fn (Request $req): Response => new Response(200, '{"ok":true}');

        // Advance clock past expiry.
        $this->now += 61;

        $response = $middleware->process(
            new Request('GET', '/api/v1/questions', headers: [
                'authorization' => 'Bearer ' . $issued->plainTextToken,
            ]),
            $next,
        );

        $this->assertProblemResponse($response, 401, 'urn:question-answer:problem:token-expired');
        self::assertArrayHasKey('WWW-Authenticate', $response->headers);
    }

    public function testRevokedTokenReturns401ProblemDocument(): void
    {
        $tokens = $this->createTokenService();
        $issued = $tokens->issue('u-1', ['member'], ['questions:read'], 3600);
        self::assertTrue($tokens->revoke($issued->record->id));

        $middleware = $this->createMiddleware($tokens);
        $next = static fn (Request $req): Response => new Response(200, '{"ok":true}');

        $response = $middleware->process(
            new Request('GET', '/api/v1/questions', headers: [
                'authorization' => 'Bearer ' . $issued->plainTextToken,
            ]),
            $next,
        );

        $this->assertProblemResponse($response, 401, 'urn:question-answer:problem:token-revoked');
    }

    public function testBroadScopeOnForeignObjectIsStillDeniedByObjectAuthorizer(): void
    {
        $tokens = $this->createTokenService();
        // Token for u-1 has wildcard "*" broad scope.
        $issued = $tokens->issue('u-1', ['member'], ['*'], 3600);
        $middleware = $this->createMiddleware($tokens);
        $capturedActor = null;
        $next = static function (Request $req) use (&$capturedActor): Response {
            $capturedActor = $req->attribute('actor');

            return new Response(200, '{"ok":true}');
        };

        // Attempting to update u-2's question is denied despite broad scope.
        $denied = $middleware->process(
            new Request('PATCH', '/api/v1/questions/q-owned-by-u2', headers: [
                'authorization' => 'Bearer ' . $issued->plainTextToken,
            ]),
            $next,
        );
        $this->assertProblemResponse($denied, 403, 'urn:question-answer:problem:forbidden');
        self::assertNull($capturedActor);

        // Updating u-1's own question succeeds and attaches the scoped Actor.
        $allowed = $middleware->process(
            new Request('PATCH', '/api/v1/questions/q-owned-by-u1', headers: [
                'authorization' => 'Bearer ' . $issued->plainTextToken,
            ]),
            $next,
        );
        self::assertSame(200, $allowed->status);
        self::assertInstanceOf(Actor::class, $capturedActor);
        self::assertSame('u-1', $capturedActor->userId);
        self::assertSame(['*'], $capturedActor->tokenScopes);
    }
}
