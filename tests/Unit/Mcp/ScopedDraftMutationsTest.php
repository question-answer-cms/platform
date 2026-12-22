<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Mcp\McpAuthorizationGuard;
use QuestionAnswer\Modules\Mcp\McpDraftMutationRegistry;
use QuestionAnswer\Modules\Mcp\McpDraftRecord;
use QuestionAnswer\Modules\Mcp\McpDraftStore;
use QuestionAnswer\Modules\Mcp\McpProtocol;
use QuestionAnswer\Modules\Mcp\McpTokenRecord;
use QuestionAnswer\Modules\Mcp\McpTokenService;
use QuestionAnswer\Modules\Mcp\McpTokenStore;
use QuestionAnswer\Modules\Mcp\StreamableHttpTransport;

/**
 * Positive and fail-closed negative security tests for MCP-004 (SEC-E-02).
 */
final class ScopedDraftMutationsTest extends TestCase
{
    public function testAllFourWriteToolsPersistUnpublishedDraftsRequiringHumanApproval(): void
    {
        [$transport, $tokenService, $draftStore, $audit] = $this->buildStack();

        $writeToken = $tokenService->issue(
            userId: 'u-editor',
            roles: ['editor'],
            scopes: [McpAuthorizationGuard::SCOPE_WRITE_DRAFTS],
            ttlSeconds: 3600,
        );

        $calls = [
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => [
                    'question_id' => 'q-101',
                    'locale' => 'en',
                    'body' => 'Proposed answer draft body.',
                ],
                'expectedType' => McpDraftRecord::TYPE_ANSWER,
            ],
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_CLARIFICATION_DRAFT,
                'arguments' => [
                    'target_id' => 'q-101',
                    'locale' => 'en',
                    'body' => 'Could you clarify PHP version?',
                ],
                'expectedType' => McpDraftRecord::TYPE_CLARIFICATION,
            ],
            [
                'name' => McpDraftMutationRegistry::TOOL_SUBMIT_FEEDBACK_DRAFT,
                'arguments' => [
                    'target_id' => 'a-201',
                    'locale' => 'de',
                    'category' => 'outdated',
                    'body' => 'Needs PHP 8.5 update.',
                ],
                'expectedType' => McpDraftRecord::TYPE_FEEDBACK,
            ],
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_TRANSLATION_DRAFT,
                'arguments' => [
                    'target_id' => 'q-101',
                    'source_locale' => 'en',
                    'locale' => 'de',
                    'title' => 'Wie läuft QuestionAnswer CMS?',
                    'body' => 'Übersetzter Entwurf.',
                ],
                'expectedType' => McpDraftRecord::TYPE_TRANSLATION,
            ],
        ];

        foreach ($calls as $index => $call) {
            $resp = $transport->handle($this->rpcRequest(
                'tools/call',
                ['name' => $call['name'], 'arguments' => $call['arguments']],
                $writeToken->plainTextToken,
            ));

            self::assertSame(200, $resp->status);
            $decoded = json_decode($resp->body, true, 64, JSON_THROW_ON_ERROR);
            $draft = $decoded['result']['structuredContent']['draft'];

            self::assertSame($call['expectedType'], $draft['draftType']);
            self::assertSame(Visibility::DRAFT->value, $draft['visibility']);
            self::assertSame(McpDraftRecord::STATUS_PENDING_APPROVAL, $draft['status']);
            self::assertFalse($draft['published']);
            self::assertTrue($draft['requiresHumanApproval']);

            $stored = $draftStore->findById($draft['draftId']);
            self::assertNotNull($stored);
            self::assertSame(Visibility::DRAFT, $stored->visibility);
            self::assertFalse($stored->published);
            self::assertSame('allowed', $audit->entries[$index]['outcome']);
        }

        self::assertCount(4, $draftStore->listAll());
    }

    public function testUnauthorizedReadOnlyTokenAndAnonymousWritesFailClosedWithoutPersisting(): void
    {
        [$transport, $tokenService, $draftStore, $audit] = $this->buildStack();

        $readOnlyToken = $tokenService->issue(
            userId: 'u-reader',
            roles: ['member'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 3600,
        );

        $readOnlyResp = $transport->handle($this->rpcRequest(
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => ['question_id' => 'q-101', 'locale' => 'en', 'body' => 'Unauthorized write'],
            ],
            $readOnlyToken->plainTextToken,
        ));
        self::assertSame(403, $readOnlyResp->status);
        $readOnlyData = json_decode($readOnlyResp->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(McpProtocol::ERROR_FORBIDDEN, $readOnlyData['error']['code']);
        self::assertSame('denied_out_of_scope', $audit->entries[0]['outcome']);

        $anonResp = $transport->handle($this->rpcRequest(
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => ['question_id' => 'q-101', 'locale' => 'en', 'body' => 'Anon write'],
            ],
            null,
        ));
        self::assertSame(401, $anonResp->status);
        self::assertSame('denied_missing_token', $audit->entries[1]['outcome']);

        self::assertCount(0, $draftStore->listAll());
    }

    public function testWebFormAuthorizerDenialBlocksWriteEvenWithWriteScope(): void
    {
        $denyingAuthorizer = new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return false;
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
                throw new \RuntimeException('Denied.');
            }
        };

        [$transport, $tokenService, $draftStore, $audit] = $this->buildStack($denyingAuthorizer);

        $writeToken = $tokenService->issue(
            userId: 'u-banned',
            roles: ['suspended'],
            scopes: [McpAuthorizationGuard::SCOPE_WRITE_DRAFTS],
            ttlSeconds: 3600,
        );

        $resp = $transport->handle($this->rpcRequest(
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => ['question_id' => 'q-101', 'locale' => 'en', 'body' => 'Should be blocked'],
            ],
            $writeToken->plainTextToken,
        ));

        self::assertSame(403, $resp->status);
        $decoded = json_decode($resp->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(McpProtocol::ERROR_FORBIDDEN, $decoded['error']['code']);
        self::assertSame('denied_unauthorized', $audit->entries[0]['outcome']);
        self::assertCount(0, $draftStore->listAll());
    }

    public function testPublishOverrideAndMissingLocaleAreRejectedFailClosed(): void
    {
        [$transport, $tokenService, $draftStore] = $this->buildStack();

        $writeToken = $tokenService->issue(
            userId: 'u-editor',
            roles: ['editor'],
            scopes: [McpAuthorizationGuard::SCOPE_WRITE_DRAFTS],
            ttlSeconds: 3600,
        );

        $publishAttempt = $transport->handle($this->rpcRequest(
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => [
                    'question_id' => 'q-101',
                    'locale' => 'en',
                    'body' => 'Try to publish directly',
                    'publish' => true,
                ],
            ],
            $writeToken->plainTextToken,
        ));
        $publishData = json_decode($publishAttempt->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(McpProtocol::ERROR_INVALID_PARAMS, $publishData['error']['code']);

        $missingLocaleAttempt = $transport->handle($this->rpcRequest(
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => [
                    'question_id' => 'q-101',
                    'body' => 'Missing locale must never be guessed',
                ],
            ],
            $writeToken->plainTextToken,
        ));
        $missingLocaleData = json_decode($missingLocaleAttempt->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(McpProtocol::ERROR_INVALID_PARAMS, $missingLocaleData['error']['code']);

        self::assertCount(0, $draftStore->listAll());
    }

    /**
     * @return array{
     *     0: StreamableHttpTransport,
     *     1: McpTokenService,
     *     2: McpDraftStore,
     *     3: AuditLogger&object{entries: list<array{action: string, actorUserId: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>}
     * }
     */
    private function buildStack(?Authorizer $authorizer = null): array
    {
        $tokenStore = new class () implements McpTokenStore {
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

        $draftStore = new class () implements McpDraftStore {
            /** @var array<string, McpDraftRecord> */
            private array $drafts = [];

            public function save(McpDraftRecord $draft): void
            {
                $this->drafts[$draft->draftId] = $draft;
            }

            public function findById(string $draftId): ?McpDraftRecord
            {
                return $this->drafts[$draftId] ?? null;
            }

            public function listAll(): array
            {
                return array_values($this->drafts);
            }
        };

        $audit = new class () implements AuditLogger {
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

        $resolvedAuthorizer = $authorizer ?? new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return $actor->isAuthenticated();
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
            }
        };

        $tokenService = new McpTokenService($tokenStore);
        $guard = new McpAuthorizationGuard($tokenService, $resolvedAuthorizer, $audit);
        $mutations = new McpDraftMutationRegistry($guard, $draftStore, ['en', 'de']);

        $transport = new StreamableHttpTransport();
        $mutations->registerOn($transport);

        return [$transport, $tokenService, $draftStore, $audit];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rpcRequest(string $method, array $params, ?string $plainTextToken): Request
    {
        $headers = [
            'content-type' => 'application/json',
            'origin' => 'https://example.test',
            'mcp-protocol-version' => McpProtocol::SPEC_VERSION,
        ];

        if ($plainTextToken !== null) {
            $headers['authorization'] = 'Bearer ' . $plainTextToken;
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params === [] ? (object) [] : $params,
        ];

        return new Request(
            method: 'POST',
            path: '/mcp',
            headers: $headers,
            body: json_encode($payload, JSON_THROW_ON_ERROR),
            scheme: 'https',
            host: 'example.test',
        );
    }
}
