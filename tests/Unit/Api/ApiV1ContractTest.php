<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Modules\Api\ApiScopeAndAuthMiddleware;
use QuestionAnswer\Modules\Api\ApiTokenRecord;
use QuestionAnswer\Modules\Api\ApiTokenService;
use QuestionAnswer\Modules\Api\ApiTokenStore;
use QuestionAnswer\Modules\Api\ApiV1Controller;
use QuestionAnswer\Modules\Api\ApiV1DataSource;
use QuestionAnswer\Modules\Api\ApiV1RouteRegistry;
use QuestionAnswer\Modules\Api\OpenApiBreakingChangeDetector;
use QuestionAnswer\Modules\Api\OpenApiDocsGenerator;

/**
 * Contract tests calling every OpenAPI v1 operation (including authentication & scope failures),
 * verifying generated API documentation, and enforcing the v1 breaking-change CI gate (API-006).
 */
final class ApiV1ContractTest extends TestCase
{
    public function testEveryOpenApiOperationSucceedsAuthorizedAndFailsClosedWithoutAuthOrScope(): void
    {
        $doc = $this->loadJson('docs/api/openapi-v1.json');
        $specOps = $this->extractSpecOperations($doc);
        self::assertNotEmpty($specOps);

        $now = 1_800_000_000;
        $tokenService = new ApiTokenService($this->inMemoryTokenStore(), static fn (): int => $now);
        $controller = new ApiV1Controller($this->stubDataSource());

        $middleware = new ApiScopeAndAuthMiddleware(
            tokens: $tokenService,
            authorizer: $this->allowAllAuthorizer(),
        );

        $allScopes = array_values(array_unique(array_map(
            static fn ($route): string => $route->requiredScope,
            ApiV1RouteRegistry::routes(),
        )));

        $fullToken = $tokenService->issue('user-1', ['admin'], $allScopes, 3600);
        $noScopeToken = $tokenService->issue('user-2', ['member'], ['unrelated:scope'], 3600);

        $sampleBodies = [
            'createQuestion' => json_encode(['title' => 'Sample', 'body' => 'Body', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            'updateQuestion' => json_encode(['title' => 'Updated', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            'createAnswer' => json_encode(['body' => 'Answer body', 'locale' => 'en'], JSON_THROW_ON_ERROR),
            'createClarification' => json_encode(['body' => 'Clarification', 'locale' => 'en'], JSON_THROW_ON_ERROR),
        ];

        $testedOps = [];

        foreach ($specOps as $entry) {
            $method = $entry['method'];
            $concretePath = str_replace(['{id}', '{slug}'], ['res-1', 'php'], $entry['path']);
            $opId = $entry['operationId'];
            $body = $sampleBodies[$opId] ?? '';
            $query = $opId === 'searchContent' ? ['q' => 'php', 'locale' => 'en'] : [];

            // 1. Missing authentication -> 401 RFC 9457 Problem Details
            $unauthReq = new Request(method: $method, path: $concretePath, query: $query, body: $body);
            $unauthResp = $middleware->process($unauthReq, static fn (Request $r): Response => $controller->handle($r));
            self::assertSame(
                401,
                $unauthResp->status,
                sprintf('Operation %s (%s %s) must reject unauthenticated callers with 401.', $opId, $method, $concretePath),
            );
            self::assertSame('application/problem+json; charset=utf-8', $unauthResp->headers['Content-Type'] ?? null);

            // 2. Insufficient scope -> 403 RFC 9457 Problem Details
            $forbiddenReq = new Request(
                method: $method,
                path: $concretePath,
                query: $query,
                headers: ['authorization' => 'Bearer ' . $noScopeToken->plainTextToken],
                body: $body,
            );
            $forbiddenResp = $middleware->process($forbiddenReq, static fn (Request $r): Response => $controller->handle($r));
            self::assertSame(
                403,
                $forbiddenResp->status,
                sprintf('Operation %s (%s %s) must reject missing scope with 403.', $opId, $method, $concretePath),
            );
            self::assertSame('application/problem+json; charset=utf-8', $forbiddenResp->headers['Content-Type'] ?? null);

            // 3. Valid token with required scope -> 200 or 201 JSON response
            $okReq = new Request(
                method: $method,
                path: $concretePath,
                query: $query,
                headers: ['authorization' => 'Bearer ' . $fullToken->plainTextToken],
                body: $body,
            );
            $okResp = $middleware->process($okReq, static fn (Request $r): Response => $controller->handle($r));
            $expectedStatus = $method === 'POST' ? 201 : 200;
            self::assertSame(
                $expectedStatus,
                $okResp->status,
                sprintf('Operation %s (%s %s) failed authorized contract call.', $opId, $method, $concretePath),
            );
            self::assertSame('application/json; charset=utf-8', $okResp->headers['Content-Type'] ?? null);

            $decoded = json_decode($okResp->body, true, 32, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertArrayHasKey('data', $decoded);

            $testedOps[] = $opId;
        }

        self::assertCount(count($specOps), $testedOps);
    }

    public function testGeneratedApiDocumentationMatchesCommittedOpenApiDocument(): void
    {
        $doc = $this->loadJson('docs/api/openapi-v1.json');
        $generated = (new OpenApiDocsGenerator())->generateMarkdown($doc);

        $docPath = $this->repoRoot() . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1-reference.md';
        self::assertFileExists($docPath);

        $committed = file_get_contents($docPath);
        self::assertIsString($committed);
        self::assertSame(
            str_replace("\r\n", "\n", $generated),
            str_replace("\r\n", "\n", $committed),
            'docs/api/v1-reference.md is out of date with docs/api/openapi-v1.json; regenerate with OpenApiDocsGenerator.',
        );
    }

    public function testCommittedOpenApiV1HasNoBreakingChangesAgainstBaseline(): void
    {
        $baseline = $this->loadJson('docs/api/v1-contract-baseline.json');
        $current = $this->loadJson('docs/api/openapi-v1.json');

        $detector = new OpenApiBreakingChangeDetector();
        self::assertSame(
            [],
            $detector->detect($baseline, $current),
            'Breaking change detected in /api/v1 OpenAPI contract.',
        );
    }

    public function testFailClosedBreakingChangeDetectorCatchesBreakingV1MutationsAndAllowsAdditiveChanges(): void
    {
        $baseline = $this->loadJson('docs/api/v1-contract-baseline.json');
        $detector = new OpenApiBreakingChangeDetector();

        // 1. Removing an existing path fails
        $removedPath = $baseline;
        unset($removedPath['paths']['/api/v1/topics']);
        self::assertNotEmpty($detector->detect($baseline, $removedPath));

        // 2. Changing an operationId fails
        $changedOpId = $baseline;
        $changedOpId['paths']['/api/v1/topics']['get']['operationId'] = 'renamedTopics';
        self::assertNotEmpty($detector->detect($baseline, $changedOpId));

        // 3. Adding a new required parameter to an existing endpoint fails
        $addedRequiredParam = $baseline;
        $addedRequiredParam['paths']['/api/v1/topics']['get']['parameters'] = [
            ['name' => 'tenant', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
        ];
        self::assertNotEmpty($detector->detect($baseline, $addedRequiredParam));

        // 4. Removing a schema property or changing its type fails
        $removedProp = $baseline;
        unset($removedProp['components']['schemas']['Topic']['properties']['slug']);
        self::assertNotEmpty($detector->detect($baseline, $removedProp));

        $changedType = $baseline;
        $changedType['components']['schemas']['Topic']['properties']['slug']['type'] = 'integer';
        self::assertNotEmpty($detector->detect($baseline, $changedType));

        // 5. Additive non-breaking change (new optional property + new endpoint) passes cleanly
        $additive = $baseline;
        $additive['components']['schemas']['Topic']['properties']['icon'] = ['type' => 'string'];
        $additive['paths']['/api/v1/health'] = [
            'get' => [
                'operationId' => 'getHealth',
                'summary' => 'Health check',
                'responses' => ['200' => ['description' => 'OK']],
            ],
        ];
        self::assertSame([], $detector->detect($baseline, $additive));
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJson(string $relativePath): array
    {
        $fullPath = $this->repoRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        self::assertFileExists($fullPath);
        $raw = file_get_contents($fullPath);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return list<array{method: string, path: string, operationId: string}>
     */
    private function extractSpecOperations(array $doc): array
    {
        $ops = [];
        $paths = is_array($doc['paths'] ?? null) ? $doc['paths'] : [];
        foreach ($paths as $path => $methods) {
            if (!is_string($path) || !is_array($methods)) {
                continue;
            }
            foreach ($methods as $method => $op) {
                if (!is_string($method) || !is_array($op)) {
                    continue;
                }
                $ops[] = [
                    'method' => strtoupper($method),
                    'path' => $path,
                    'operationId' => is_string($op['operationId'] ?? null) ? $op['operationId'] : '',
                ];
            }
        }

        return $ops;
    }

    private function inMemoryTokenStore(): ApiTokenStore
    {
        return new class () implements ApiTokenStore {
            /** @var array<string, ApiTokenRecord> */
            private array $byHash = [];

            public function save(ApiTokenRecord $record): void
            {
                $this->byHash[$record->tokenHash] = $record;
            }

            public function findByHash(string $tokenHash): ?ApiTokenRecord
            {
                return $this->byHash[$tokenHash] ?? null;
            }

            public function revoke(string $tokenId, int $revokedAt): bool
            {
                return false;
            }
        };
    }

    private function allowAllAuthorizer(): Authorizer
    {
        return new class () implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string|null $resource = null): bool
            {
                return $actor->isAuthenticated();
            }

            public function authorize(Actor $actor, string $ability, object|string|null $resource = null): void
            {
                if (!$this->allows($actor, $ability, $resource)) {
                    throw new \RuntimeException('Forbidden');
                }
            }
        };
    }

    private function stubDataSource(): ApiV1DataSource
    {
        return new class () implements ApiV1DataSource {
            public function listQuestions(?string $locale = null): array
            {
                return [['id' => 'res-1', 'title' => 'Sample Question', 'locale' => $locale ?? 'en']];
            }

            public function findQuestion(string $id): array
            {
                return ['id' => $id, 'title' => 'Sample Question', 'locale' => 'en'];
            }

            public function createQuestion(array $payload): array
            {
                return ['id' => 'res-2', 'title' => $payload['title'] ?? '', 'locale' => $payload['locale'] ?? 'en'];
            }

            public function updateQuestion(string $id, array $payload): array
            {
                return ['id' => $id, 'title' => $payload['title'] ?? '', 'locale' => $payload['locale'] ?? 'en'];
            }

            public function listAnswers(string $questionId): array
            {
                return [['id' => 'ans-1', 'questionId' => $questionId, 'body' => 'Sample answer']];
            }

            public function createAnswer(string $questionId, array $payload): array
            {
                return ['id' => 'ans-2', 'questionId' => $questionId, 'body' => $payload['body'] ?? ''];
            }

            public function findAnswer(string $id): array
            {
                return ['id' => $id, 'questionId' => 'res-1', 'body' => 'Sample answer'];
            }

            public function listClarifications(string $questionId): array
            {
                return [['id' => 'clr-1', 'questionId' => $questionId, 'body' => 'Clarification']];
            }

            public function createClarification(string $questionId, array $payload): array
            {
                return ['id' => 'clr-2', 'questionId' => $questionId, 'body' => $payload['body'] ?? ''];
            }

            public function listTopics(): array
            {
                return [['id' => 'top-1', 'slug' => 'php', 'name' => 'PHP']];
            }

            public function findTopic(string $slug): array
            {
                return ['id' => 'top-1', 'slug' => $slug, 'name' => 'PHP'];
            }

            public function search(string $query, ?string $locale = null): array
            {
                return [['id' => 'res-1', 'type' => 'question', 'title' => 'Sample Question', 'locale' => $locale ?? 'en']];
            }
        };
    }
}
