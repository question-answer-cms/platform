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
use QuestionAnswer\Modules\Mcp\McpAnswerRecord;
use QuestionAnswer\Modules\Mcp\McpAuthorizationGuard;
use QuestionAnswer\Modules\Mcp\McpConformanceResult;
use QuestionAnswer\Modules\Mcp\McpConformanceSuite;
use QuestionAnswer\Modules\Mcp\McpDraftMutationRegistry;
use QuestionAnswer\Modules\Mcp\McpDraftRecord;
use QuestionAnswer\Modules\Mcp\McpDraftStore;
use QuestionAnswer\Modules\Mcp\McpLocaleContext;
use QuestionAnswer\Modules\Mcp\McpProtocol;
use QuestionAnswer\Modules\Mcp\McpQuestionRecord;
use QuestionAnswer\Modules\Mcp\McpReadOnlyDataSource;
use QuestionAnswer\Modules\Mcp\McpReadOnlyRegistry;
use QuestionAnswer\Modules\Mcp\McpServerInfo;
use QuestionAnswer\Modules\Mcp\McpTokenRecord;
use QuestionAnswer\Modules\Mcp\McpTokenService;
use QuestionAnswer\Modules\Mcp\McpTokenStore;
use QuestionAnswer\Modules\Mcp\McpTopicRecord;
use QuestionAnswer\Modules\Mcp\StreamableHttpTransport;

/**
 * Pinned MCP 2025-03-26 conformance suite and public MCP client wire-compatibility
 * tests executed in CI (MCP-006, ADR 0008, SEC-J-01).
 */
final class ConformanceAndCompatibilityTest extends TestCase
{
    public function testPinnedMcp20250326ConformanceSuitePassesAllChecks(): void
    {
        $transport = $this->buildReadOnlyTransport();
        $suite = new McpConformanceSuite();

        $report = $suite->run($transport, trustedOrigin: 'https://qa.example', host: 'qa.example');

        self::assertSame(McpProtocol::SPEC_VERSION, $report->specVersion);
        self::assertSame(10, $report->totalCount());
        self::assertSame(10, $report->passedCount());
        self::assertTrue($report->allPassed());
        self::assertSame([], $report->failedResults());
    }

    public function testCompatibilityWithOfficialMcpInspectorStreamableHttpClient(): void
    {
        $transport = $this->buildReadOnlyTransport();

        // 1. Official MCP Inspector Streamable HTTP initialize handshake
        //    (sends Accept: application/json, text/event-stream and Origin).
        $initResponse = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                'accept' => 'application/json, text/event-stream',
                'origin' => 'https://qa.example',
            ],
            body: json_encode([
                'jsonrpc' => '2.0',
                'id' => 0,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-03-26',
                    'capabilities' => [
                        'roots' => ['listChanged' => true],
                    ],
                    'clientInfo' => [
                        'name' => 'mcp-inspector',
                        'version' => '0.14.0',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            host: 'qa.example',
        ));

        self::assertSame(200, $initResponse->status);
        self::assertSame('2025-03-26', $initResponse->headers[McpProtocol::HEADER_PROTOCOL_VERSION] ?? null);
        /** @var array<string, mixed> $initDecoded */
        $initDecoded = json_decode($initResponse->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $initDecoded['jsonrpc']);
        self::assertSame(0, $initDecoded['id']);
        self::assertIsArray($initDecoded['result']);
        self::assertSame('2025-03-26', $initDecoded['result']['protocolVersion']);

        // 2. Client sends notifications/initialized notification.
        $notifResponse = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                'accept' => 'application/json, text/event-stream',
                'mcp-protocol-version' => '2025-03-26',
            ],
            body: '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            host: 'qa.example',
        ));
        self::assertSame(202, $notifResponse->status);
        self::assertSame('', $notifResponse->body);

        // 3. Client lists tools and invokes search_questions with locale fallback (de -> en).
        $toolsList = $this->postJsonRpc($transport, 'tools/list', [], 1);
        self::assertSame(200, $toolsList['status']);
        self::assertIsArray($toolsList['body']['result']['tools'] ?? null);
        $toolNames = array_map(
            static fn (array $t): string => (string) $t['name'],
            $toolsList['body']['result']['tools'],
        );
        self::assertContains(McpReadOnlyRegistry::TOOL_SEARCH_QUESTIONS, $toolNames);
        self::assertContains(McpReadOnlyRegistry::TOOL_GET_QUESTION, $toolNames);

        $searchCall = $this->postJsonRpc(
            $transport,
            'tools/call',
            [
                'name' => McpReadOnlyRegistry::TOOL_SEARCH_QUESTIONS,
                'arguments' => ['query' => 'passkeys', 'locale' => 'de', 'limit' => 5],
            ],
            2,
        );
        self::assertSame(200, $searchCall['status']);
        $content = $searchCall['body']['result']['content'] ?? null;
        self::assertIsArray($content);
        self::assertSame('text', $content[0]['type'] ?? null);
        self::assertStringContainsString('q-101', (string) ($content[0]['text'] ?? ''));

        // 4. Client lists and reads a public resource URI.
        $resourcesList = $this->postJsonRpc($transport, 'resources/list', [], 3);
        self::assertSame(200, $resourcesList['status']);
        self::assertIsArray($resourcesList['body']['result']['resources'] ?? null);

        $resourceRead = $this->postJsonRpc(
            $transport,
            'resources/read',
            ['uri' => 'qa://questions/q-101'],
            4,
        );
        self::assertSame(200, $resourceRead['status']);
        $contents = $resourceRead['body']['result']['contents'] ?? null;
        self::assertIsArray($contents);
        self::assertSame('qa://questions/q-101', $contents[0]['uri'] ?? null);
    }

    public function testCompatibilityWithAuthenticatedPublicMcpClientDraftWriteFlow(): void
    {
        [$transport, $tokenService, $draftStore] = $this->buildMutationTransport();

        $writeToken = $tokenService->issue(
            userId: 'u-editor',
            roles: ['editor'],
            scopes: [McpAuthorizationGuard::SCOPE_WRITE_DRAFTS],
            ttlSeconds: 3600,
        );
        $readOnlyToken = $tokenService->issue(
            userId: 'u-reader',
            roles: ['editor'],
            scopes: [McpAuthorizationGuard::SCOPE_READ],
            ttlSeconds: 3600,
        );

        // Claude Code / Claude Desktop Streamable HTTP initialize + draft proposal.
        $init = $this->postJsonRpc(
            $transport,
            'initialize',
            [
                'protocolVersion' => '2025-03-26',
                'capabilities' => [],
                'clientInfo' => ['name' => 'claude-code', 'version' => '1.0.0'],
            ],
            1,
            $writeToken->plainTextToken,
        );
        self::assertSame(200, $init['status']);
        self::assertSame('2025-03-26', $init['body']['result']['protocolVersion'] ?? null);

        $draftCall = $this->postJsonRpc(
            $transport,
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => [
                    'question_id' => 'q-101',
                    'locale' => 'en',
                    'body' => 'Enable WebAuthn passkeys over HTTPS.',
                ],
            ],
            2,
            $writeToken->plainTextToken,
        );
        self::assertSame(200, $draftCall['status']);
        self::assertCount(1, $draftStore->listAll());
        self::assertFalse($draftStore->listAll()[0]->published);

        // Out-of-scope read-only token is refused fail-closed.
        $denied = $this->postJsonRpc(
            $transport,
            'tools/call',
            [
                'name' => McpDraftMutationRegistry::TOOL_PROPOSE_ANSWER_DRAFT,
                'arguments' => [
                    'question_id' => 'q-101',
                    'locale' => 'en',
                    'body' => 'Should be denied.',
                ],
            ],
            3,
            $readOnlyToken->plainTextToken,
        );
        self::assertSame(McpProtocol::ERROR_FORBIDDEN, $denied['body']['error']['code'] ?? null);
    }

    public function testConformanceSuiteDetectsMissingHandlersAndOversizedBodyFailsClosed(): void
    {
        // Bare transport without tools/list or resources/list must fail SPEC-09 and SPEC-10.
        $bareTransport = new StreamableHttpTransport(new McpServerInfo(), ['https://qa.example']);
        $report = (new McpConformanceSuite())->run($bareTransport);

        self::assertFalse($report->allPassed());
        $failedIds = array_map(
            static fn (McpConformanceResult $r): string => $r->id,
            $report->failedResults(),
        );
        self::assertContains('SPEC-09', $failedIds);
        self::assertContains('SPEC-10', $failedIds);

        // Oversized payload > 1 MiB must be refused with 413.
        $oversized = $bareTransport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: ['content-type' => 'application/json'],
            body: str_repeat('a', StreamableHttpTransport::MAX_BODY_BYTES + 1),
            host: 'qa.example',
        ));
        self::assertSame(413, $oversized->status);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function postJsonRpc(
        StreamableHttpTransport $transport,
        string $method,
        array $params,
        int $id,
        ?string $bearerToken = null,
    ): array {
        $headers = [
            'content-type' => 'application/json',
            'accept' => 'application/json, text/event-stream',
            'mcp-protocol-version' => McpProtocol::SPEC_VERSION,
        ];

        if ($bearerToken !== null) {
            $headers['authorization'] = 'Bearer ' . $bearerToken;
        }

        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: $headers,
            body: json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => $method,
                'params' => $params,
            ], JSON_THROW_ON_ERROR),
            host: 'qa.example',
        ));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);

        return ['status' => $response->status, 'body' => $decoded];
    }

    private function buildReadOnlyTransport(): StreamableHttpTransport
    {
        $question = new McpQuestionRecord(
            id: 'q-101',
            slug: 'configure-passkeys',
            locale: 'en',
            title: 'Configure WebAuthn passkeys on shared hosting',
            body: 'Enable passkeys over HTTPS.',
            authorName: 'alice',
            visibility: Visibility::PUBLIC,
            updatedAt: '2026-12-20T10:00:00Z',
            topics: ['security'],
            publishedLocales: ['en'],
            answerCount: 1,
        );
        $answer = new McpAnswerRecord(
            id: 'a-201',
            questionId: 'q-101',
            locale: 'en',
            body: 'Use HTTPS and a valid relying party origin.',
            authorName: 'bob',
            visibility: Visibility::PUBLIC,
            accepted: true,
            updatedAt: '2026-12-20T11:00:00Z',
        );
        $topic = new McpTopicRecord(
            id: 't-1',
            slug: 'security',
            locale: 'en',
            name: 'Security',
            description: 'Auth and hardening',
            visibility: Visibility::PUBLIC,
            questionCount: 1,
        );

        $dataSource = new class ($question, $answer, $topic) implements McpReadOnlyDataSource {
            public function __construct(
                private readonly McpQuestionRecord $question,
                private readonly McpAnswerRecord $answer,
                private readonly McpTopicRecord $topic,
            ) {
            }

            public function searchQuestions(string $query, string $locale, int $limit): array
            {
                return [$this->question];
            }

            public function findQuestion(string $idOrSlug, string $locale): ?McpQuestionRecord
            {
                return ($idOrSlug === $this->question->id || $idOrSlug === $this->question->slug)
                    ? $this->question
                    : null;
            }

            public function findAnswerThread(string $questionId, string $locale): array
            {
                return $questionId === $this->question->id ? [$this->answer] : [];
            }

            public function listTopics(string $locale, int $limit): array
            {
                return [$this->topic];
            }
        };

        $rateLimiter = new class () implements RateLimiter {
            public function hit(string $key, int $maxAttempts, int $windowSeconds): array
            {
                return ['allowed' => true, 'remaining' => $maxAttempts - 1, 'retryAfterSeconds' => 0];
            }

            public function reset(string $key): void
            {
            }
        };

        $localeResolver = new class () implements LocaleResolver {
            public function resolve(
                ?string $explicitLocale,
                ?string $acceptLanguage,
                array $available,
                string $default,
            ): string {
                if ($explicitLocale !== null && in_array($explicitLocale, $available, true)) {
                    return $explicitLocale;
                }

                return $default;
            }

            public function fallbackChain(string $locale, array $available, string $default): array
            {
                return $locale === $default ? [$default] : [$locale, $default];
            }
        };

        $registry = new McpReadOnlyRegistry(
            dataSource: $dataSource,
            localeContext: new McpLocaleContext($localeResolver, ['en', 'de'], 'en'),
            rateLimiter: $rateLimiter,
            allowAnonymous: true,
        );

        $transport = new StreamableHttpTransport(
            new McpServerInfo(),
            ['https://qa.example'],
        );
        $registry->registerOn($transport);

        return $transport;
    }

    /**
     * @return array{0: StreamableHttpTransport, 1: McpTokenService, 2: McpDraftStore}
     */
    private function buildMutationTransport(): array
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
                    if (hash_equals($record->tokenHash, $tokenHash)) {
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
            /** @var list<McpDraftRecord> */
            private array $records = [];

            public function save(McpDraftRecord $record): void
            {
                $this->records[] = $record;
            }

            public function findById(string $draftId): ?McpDraftRecord
            {
                foreach ($this->records as $record) {
                    if ($record->draftId === $draftId) {
                        return $record;
                    }
                }

                return null;
            }

            public function listAll(): array
            {
                return $this->records;
            }
        };

        $audit = new class () implements AuditLogger {
            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
            }
        };

        $authorizer = new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return $actor->isAuthenticated();
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
            }
        };

        $tokenService = new McpTokenService($tokenStore);
        $guard = new McpAuthorizationGuard($tokenService, $authorizer, $audit);
        $mutations = new McpDraftMutationRegistry($guard, $draftStore, ['en', 'de']);

        $transport = new StreamableHttpTransport(new McpServerInfo(), ['https://qa.example']);
        $mutations->registerOn($transport);

        return [$transport, $tokenService, $draftStore];
    }
}
