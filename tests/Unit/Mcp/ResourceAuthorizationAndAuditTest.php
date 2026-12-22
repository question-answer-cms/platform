<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Localization\LocaleResolver;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\RateLimiter;
use QuestionAnswer\Modules\Mcp\McpAuthorizationGuard;
use QuestionAnswer\Modules\Mcp\McpLocaleContext;
use QuestionAnswer\Modules\Mcp\McpProtocol;
use QuestionAnswer\Modules\Mcp\McpQuestionRecord;
use QuestionAnswer\Modules\Mcp\McpReadOnlyDataSource;
use QuestionAnswer\Modules\Mcp\McpReadOnlyRegistry;
use QuestionAnswer\Modules\Mcp\McpRpcException;
use QuestionAnswer\Modules\Mcp\McpTokenRecord;
use QuestionAnswer\Modules\Mcp\McpTokenService;
use QuestionAnswer\Modules\Mcp\McpTokenStore;
use QuestionAnswer\Modules\Mcp\StreamableHttpTransport;

/**
 * Positive and fail-closed negative security tests for MCP-003 (SEC-E-04).
 */
final class ResourceAuthorizationAndAuditTest extends TestCase
{
    public function testValidScopedTokenPassesObjectAuthorizationAndIsAuditedWithoutLeakingSecret(): void
    {
        $store = $this->inMemoryTokenStore();
        $tokenService = new McpTokenService($store);
        $audit = $this->inMemoryAuditLogger();

        $issued = $tokenService->issue(
            userId: 'u-42',
            roles: ['member'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 3600,
            label: 'Read agent',
            now: 1700000000,
        );

        self::assertStringStartsWith(McpTokenService::TOKEN_PREFIX, $issued->plainTextToken);
        self::assertSame(hash('sha256', $issued->plainTextToken), $issued->record->tokenHash);
        self::assertNotSame($issued->plainTextToken, $issued->record->tokenHash);

        $guard = new McpAuthorizationGuard($tokenService, $this->allowingAuthorizer(), $audit);
        $request = $this->authenticatedRequest($issued->plainTextToken);

        $ctx = $guard->authorizeAndAudit(
            request: $request,
            toolName: 'get_question',
            requiredScope: McpAuthorizationGuard::SCOPE_READ,
            ability: 'mcp.tool.get_question',
            resource: 'q-101',
            targetType: 'question',
            targetId: 'q-101',
            requireToken: true,
            now: 1700000100,
        );

        self::assertSame('u-42', $ctx->actor->userId);
        self::assertSame($issued->record->tokenId, $ctx->tokenId);
        self::assertCount(1, $audit->entries);
        self::assertSame('mcp.tool_call', $audit->entries[0]['action']);
        self::assertSame('allowed', $audit->entries[0]['outcome']);
        self::assertSame($issued->record->tokenId, $audit->entries[0]['metadata']['token_id']);
        self::assertSame('get_question', $audit->entries[0]['metadata']['tool']);
        self::assertStringNotContainsString(
            $issued->plainTextToken,
            json_encode($audit->entries[0], JSON_THROW_ON_ERROR),
        );
    }

    public function testExpiredTokenFailsClosedWith401AndAuditRecord(): void
    {
        $store = $this->inMemoryTokenStore();
        $tokenService = new McpTokenService($store);
        $audit = $this->inMemoryAuditLogger();

        $issued = $tokenService->issue(
            userId: 'u-42',
            roles: ['member'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 60,
            now: 1700000000,
        );

        $guard = new McpAuthorizationGuard($tokenService, $this->allowingAuthorizer(), $audit);
        $request = $this->authenticatedRequest($issued->plainTextToken);

        try {
            $guard->authorizeAndAudit(
                request: $request,
                toolName: 'search_questions',
                requiredScope: McpAuthorizationGuard::SCOPE_READ,
                ability: 'mcp.tool.search_questions',
                resource: 'question',
                requireToken: true,
                now: 1700000060,
            );
            self::fail('Expected expired MCP token to be rejected.');
        } catch (McpRpcException $exception) {
            self::assertSame(401, $exception->httpStatus);
            self::assertSame(McpProtocol::ERROR_UNAUTHORIZED, $exception->rpcCode);
        }

        self::assertCount(1, $audit->entries);
        self::assertSame('denied_expired_token', $audit->entries[0]['outcome']);
        self::assertSame($issued->record->tokenId, $audit->entries[0]['metadata']['token_id']);
        self::assertSame('search_questions', $audit->entries[0]['metadata']['tool']);
    }

    public function testRevokedTokenFailsClosedWith401AndAuditRecord(): void
    {
        $store = $this->inMemoryTokenStore();
        $tokenService = new McpTokenService($store);
        $audit = $this->inMemoryAuditLogger();

        $issued = $tokenService->issue(
            userId: 'u-42',
            roles: ['member'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 3600,
            now: 1700000000,
        );

        self::assertTrue($tokenService->revoke($issued->record->tokenId, 1700000010));

        $guard = new McpAuthorizationGuard($tokenService, $this->allowingAuthorizer(), $audit);
        $request = $this->authenticatedRequest($issued->plainTextToken);

        try {
            $guard->authorizeAndAudit(
                request: $request,
                toolName: 'get_answer_thread',
                requiredScope: McpAuthorizationGuard::SCOPE_READ,
                ability: 'mcp.tool.get_answer_thread',
                resource: 'q-101',
                requireToken: true,
                now: 1700000020,
            );
            self::fail('Expected revoked MCP token to be rejected.');
        } catch (McpRpcException $exception) {
            self::assertSame(401, $exception->httpStatus);
            self::assertSame(McpProtocol::ERROR_UNAUTHORIZED, $exception->rpcCode);
        }

        self::assertCount(1, $audit->entries);
        self::assertSame('denied_revoked_token', $audit->entries[0]['outcome']);
        self::assertSame($issued->record->tokenId, $audit->entries[0]['metadata']['token_id']);
        self::assertSame('get_answer_thread', $audit->entries[0]['metadata']['tool']);
    }

    public function testOutOfScopeTokenFailsClosedWith403AndAuditRecord(): void
    {
        $store = $this->inMemoryTokenStore();
        $tokenService = new McpTokenService($store);
        $audit = $this->inMemoryAuditLogger();

        $issued = $tokenService->issue(
            userId: 'u-42',
            roles: ['member'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 3600,
            now: 1700000000,
        );

        $guard = new McpAuthorizationGuard($tokenService, $this->allowingAuthorizer(), $audit);
        $request = $this->authenticatedRequest($issued->plainTextToken);

        try {
            $guard->authorizeAndAudit(
                request: $request,
                toolName: 'propose_answer_draft',
                requiredScope: McpAuthorizationGuard::SCOPE_WRITE_DRAFTS,
                ability: 'mcp.tool.propose_answer_draft',
                resource: 'q-101',
                requireToken: true,
                now: 1700000020,
            );
            self::fail('Expected out-of-scope MCP token to be rejected.');
        } catch (McpRpcException $exception) {
            self::assertSame(403, $exception->httpStatus);
            self::assertSame(McpProtocol::ERROR_FORBIDDEN, $exception->rpcCode);
        }

        self::assertCount(1, $audit->entries);
        self::assertSame('denied_out_of_scope', $audit->entries[0]['outcome']);
        self::assertSame($issued->record->tokenId, $audit->entries[0]['metadata']['token_id']);
        self::assertSame('propose_answer_draft', $audit->entries[0]['metadata']['tool']);
    }

    public function testObjectLevelAuthorizerDenialFailsClosedEndToEndOverTransport(): void
    {
        $store = $this->inMemoryTokenStore();
        $tokenService = new McpTokenService($store);
        $audit = $this->inMemoryAuditLogger();

        $issued = $tokenService->issue(
            userId: 'u-42',
            roles: ['member'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 3600,
        );

        $objectDenyingAuthorizer = new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return !($resource instanceof McpQuestionRecord && $resource->id === 'q-restricted');
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
                if (!$this->allows($actor, $ability, $resource)) {
                    throw new \RuntimeException('Denied.');
                }
            }
        };

        $guard = new McpAuthorizationGuard($tokenService, $objectDenyingAuthorizer, $audit);

        $dataSource = new class () implements McpReadOnlyDataSource {
            public function searchQuestions(string $query, string $locale, int $limit): array
            {
                return [];
            }

            public function findQuestion(string $idOrSlug, string $locale): ?McpQuestionRecord
            {
                if ($idOrSlug === '') {
                    return null;
                }

                return new McpQuestionRecord(
                    id: $idOrSlug,
                    slug: $idOrSlug,
                    locale: 'en',
                    title: 'Restricted question',
                    body: 'Body',
                    authorName: 'Ada',
                    visibility: Visibility::PUBLIC,
                    updatedAt: '2026-12-21T18:00:00Z',
                );
            }

            public function findAnswerThread(string $questionId, string $locale): array
            {
                return [];
            }

            public function listTopics(string $locale, int $limit): array
            {
                return [];
            }
        };

        $resolver = new class () implements LocaleResolver {
            public function resolve(?string $explicitLocale, ?string $acceptLanguage, array $available, string $default): string
            {
                return $default;
            }

            public function fallbackChain(string $locale, array $available, string $default): array
            {
                return [$default];
            }
        };

        $rateLimiter = new class () implements RateLimiter {
            public function hit(string $key, int $maxAttempts, int $windowSeconds): array
            {
                return ['allowed' => true, 'remaining' => 10, 'retryAfterSeconds' => 60];
            }

            public function reset(string $key): void
            {
            }
        };

        $transport = new StreamableHttpTransport();
        $registry = new McpReadOnlyRegistry(
            dataSource: $dataSource,
            localeContext: new McpLocaleContext($resolver, ['en'], 'en'),
            rateLimiter: $rateLimiter,
            allowAnonymous: false,
            authorizationGuard: $guard,
        );
        $registry->registerOn($transport);

        $deniedResponse = $transport->handle($this->rpcRequest(
            'tools/call',
            ['name' => 'get_question', 'arguments' => ['id' => 'q-restricted']],
            $issued->plainTextToken,
        ));
        self::assertSame(403, $deniedResponse->status);
        $deniedBody = json_decode($deniedResponse->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(McpProtocol::ERROR_FORBIDDEN, $deniedBody['error']['code']);
        self::assertSame('denied_unauthorized', $audit->entries[0]['outcome']);
        self::assertSame($issued->record->tokenId, $audit->entries[0]['metadata']['token_id']);

        $allowedResponse = $transport->handle($this->rpcRequest(
            'tools/call',
            ['name' => 'get_question', 'arguments' => ['id' => 'q-open']],
            $issued->plainTextToken,
        ));
        self::assertSame(200, $allowedResponse->status);
        self::assertSame('allowed', $audit->entries[1]['outcome']);
        self::assertSame('get_question', $audit->entries[1]['metadata']['tool']);
    }

    private function inMemoryTokenStore(): McpTokenStore
    {
        return new class () implements McpTokenStore {
            /** @var array<string, McpTokenRecord> */
            private array $byId = [];

            public function save(McpTokenRecord $record): void
            {
                $this->byId[$record->tokenId] = $record;
            }

            public function findByHash(string $tokenHash): ?McpTokenRecord
            {
                foreach ($this->byId as $record) {
                    if ($record->tokenHash === $tokenHash) {
                        return $record;
                    }
                }

                return null;
            }

            public function findById(string $tokenId): ?McpTokenRecord
            {
                return $this->byId[$tokenId] ?? null;
            }

            public function revoke(string $tokenId, int $revokedAt): bool
            {
                if (!isset($this->byId[$tokenId])) {
                    return false;
                }

                $this->byId[$tokenId] = $this->byId[$tokenId]->withRevokedAt($revokedAt);

                return true;
            }
        };
    }

    /**
     * @return AuditLogger&object{entries: list<array{action: string, actorUserId: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>}
     */
    private function inMemoryAuditLogger(): AuditLogger
    {
        return new class () implements AuditLogger {
            /** @var list<array{action: string, actorUserId: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, scalar|null>}> */
            public array $entries = [];

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                $this->entries[] = [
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

    private function allowingAuthorizer(): Authorizer
    {
        return new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return true;
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
            }
        };
    }

    private function authenticatedRequest(string $plainTextToken): Request
    {
        return new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'authorization' => 'Bearer ' . $plainTextToken,
                'content-type' => 'application/json',
            ],
            scheme: 'https',
            host: 'example.test',
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rpcRequest(string $method, array $params, string $plainTextToken): Request
    {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params === [] ? (object) [] : $params,
        ];

        return new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'authorization' => 'Bearer ' . $plainTextToken,
                'content-type' => 'application/json',
                'origin' => 'https://example.test',
                'mcp-protocol-version' => McpProtocol::SPEC_VERSION,
            ],
            body: json_encode($payload, JSON_THROW_ON_ERROR),
            scheme: 'https',
            host: 'example.test',
        );
    }
}
