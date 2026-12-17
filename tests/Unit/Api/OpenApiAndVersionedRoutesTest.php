<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Modules\Api\ApiRouteDefinition;
use QuestionAnswer\Modules\Api\ApiV1Controller;
use QuestionAnswer\Modules\Api\ApiV1DataSource;
use QuestionAnswer\Modules\Api\ApiV1RouteRegistry;
use QuestionAnswer\Modules\Api\OpenApiValidator;

/**
 * Verifies API-001: committed OpenAPI 3.1.0 document validity, zero bidirectional drift
 * against ApiV1RouteRegistry, and JSON responses with stable IDs across questions,
 * answers, clarifications, topics, and search.
 */
final class OpenApiAndVersionedRoutesTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function loadOpenApiDocument(): array
    {
        $path = dirname(__DIR__, 3) . '/docs/api/openapi-v1.json';
        self::assertFileExists($path);

        $raw = file_get_contents($path);
        self::assertIsString($raw);

        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function createController(): ApiV1Controller
    {
        $data = new class () implements ApiV1DataSource {
            public function listQuestions(?string $locale = null): array
            {
                return [
                    [
                        'id' => 'q-101',
                        'slug' => 'php-85-shared-hosting',
                        'title' => 'How does QuestionAnswer run on shared hosting?',
                        'locale' => $locale ?? 'en',
                    ],
                ];
            }

            public function findQuestion(string $id): ?array
            {
                if ($id !== 'q-101') {
                    return null;
                }

                return [
                    'id' => 'q-101',
                    'slug' => 'php-85-shared-hosting',
                    'title' => 'How does QuestionAnswer run on shared hosting?',
                    'body' => 'Uses PHP 8.5 and MySQL 8.4.',
                    'locale' => 'en',
                ];
            }

            public function createQuestion(array $payload): array
            {
                return [
                    'id' => 'q-102',
                    'slug' => 'new-question',
                    'title' => (string) ($payload['title'] ?? ''),
                    'body' => (string) ($payload['body'] ?? ''),
                    'locale' => (string) ($payload['locale'] ?? 'en'),
                ];
            }

            public function updateQuestion(string $id, array $payload): ?array
            {
                if ($id !== 'q-101') {
                    return null;
                }

                return [
                    'id' => 'q-101',
                    'slug' => 'php-85-shared-hosting',
                    'title' => (string) ($payload['title'] ?? 'Updated'),
                    'locale' => 'en',
                ];
            }

            public function listAnswers(string $questionId): array
            {
                return [
                    ['id' => 'a-201', 'question_id' => $questionId, 'body' => 'Deploy via FTP or Git.'],
                ];
            }

            public function createAnswer(string $questionId, array $payload): array
            {
                return [
                    'id' => 'a-202',
                    'question_id' => $questionId,
                    'body' => (string) ($payload['body'] ?? ''),
                ];
            }

            public function findAnswer(string $id): ?array
            {
                return $id === 'a-201'
                    ? ['id' => 'a-201', 'question_id' => 'q-101', 'body' => 'Deploy via FTP or Git.']
                    : null;
            }

            public function listClarifications(string $questionId): array
            {
                return [
                    ['id' => 'c-301', 'question_id' => $questionId, 'body' => 'Which PHP extensions are required?'],
                ];
            }

            public function createClarification(string $questionId, array $payload): array
            {
                return [
                    'id' => 'c-302',
                    'question_id' => $questionId,
                    'body' => (string) ($payload['body'] ?? ''),
                ];
            }

            public function listTopics(): array
            {
                return [
                    ['id' => 't-1', 'slug' => 'php', 'name' => 'PHP'],
                ];
            }

            public function findTopic(string $slug): ?array
            {
                return $slug === 'php' ? ['id' => 't-1', 'slug' => 'php', 'name' => 'PHP'] : null;
            }

            public function search(string $query, ?string $locale = null): array
            {
                return [
                    [
                        'id' => 'q-101',
                        'type' => 'question',
                        'title' => 'Match for ' . $query,
                        'locale' => $locale ?? 'en',
                    ],
                ];
            }
        };

        return new ApiV1Controller($data);
    }

    public function testCommittedOpenApi31DocumentIsValidAndHasZeroDriftFromRoutes(): void
    {
        $doc = $this->loadOpenApiDocument();
        $validator = new OpenApiValidator();

        self::assertSame([], $validator->validateDocument($doc));
        self::assertSame([], $validator->detectDrift($doc, ApiV1RouteRegistry::routes()));
    }

    public function testDriftDetectorFailsWhenRouteIsMissingExtraOrMismatched(): void
    {
        $doc = $this->loadOpenApiDocument();
        $validator = new OpenApiValidator();

        // 1. Extra route in code missing from OpenAPI spec.
        $routesWithExtra = ApiV1RouteRegistry::routes();
        $routesWithExtra[] = new ApiRouteDefinition(
            method: 'DELETE',
            path: '/api/v1/questions/{id}',
            operationId: 'deleteQuestion',
            summary: 'Delete a question',
            requiredScope: 'questions:write',
            tag: 'Questions',
        );
        $missingErrors = $validator->detectDrift($doc, $routesWithExtra);
        self::assertNotEmpty($missingErrors);
        self::assertStringContainsString('DELETE /api/v1/questions/{id}', $missingErrors[0]);

        // 2. Extra undocumented operation in OpenAPI spec not present in code.
        $docWithExtra = $doc;
        /** @var array<string, mixed> $paths */
        $paths = $docWithExtra['paths'];
        $paths['/api/v1/undocumented'] = [
            'get' => ['operationId' => 'ghostOp', 'responses' => ['200' => ['description' => 'ok']]],
        ];
        $docWithExtra['paths'] = $paths;
        $extraErrors = $validator->detectDrift($docWithExtra, ApiV1RouteRegistry::routes());
        self::assertNotEmpty($extraErrors);
        self::assertStringContainsString('/api/v1/undocumented', $extraErrors[0]);

        // 3. Mismatched operationId between code and spec.
        $docWithMismatch = $doc;
        /** @var array<string, array<string, array<string, mixed>>> $mismatchPaths */
        $mismatchPaths = $docWithMismatch['paths'];
        $mismatchPaths['/api/v1/topics']['get']['operationId'] = 'renamedTopicsOp';
        $docWithMismatch['paths'] = $mismatchPaths;
        $mismatchErrors = $validator->detectDrift($docWithMismatch, ApiV1RouteRegistry::routes());
        self::assertNotEmpty($mismatchErrors);
        self::assertStringContainsString('OperationId drift', $mismatchErrors[0]);
    }

    public function testVersionedRoutesReturnJsonWithStableIdsAcrossAllResources(): void
    {
        $controller = $this->createController();

        $cases = [
            ['GET', '/api/v1/questions', [], '', 200, 'q-101'],
            ['GET', '/api/v1/questions/q-101', [], '', 200, 'q-101'],
            ['POST', '/api/v1/questions', [], '{"title":"New","body":"Body","locale":"en"}', 201, 'q-102'],
            ['PATCH', '/api/v1/questions/q-101', [], '{"title":"Updated"}', 200, 'q-101'],
            ['GET', '/api/v1/questions/q-101/answers', [], '', 200, 'a-201'],
            ['POST', '/api/v1/questions/q-101/answers', [], '{"body":"Answer","locale":"en"}', 201, 'a-202'],
            ['GET', '/api/v1/answers/a-201', [], '', 200, 'a-201'],
            ['GET', '/api/v1/questions/q-101/clarifications', [], '', 200, 'c-301'],
            ['POST', '/api/v1/questions/q-101/clarifications', [], '{"body":"Clarify","locale":"en"}', 201, 'c-302'],
            ['GET', '/api/v1/topics', [], '', 200, 't-1'],
            ['GET', '/api/v1/topics/php', [], '', 200, 't-1'],
            ['GET', '/api/v1/search', ['q' => 'hosting'], '', 200, 'q-101'],
        ];

        foreach ($cases as [$method, $path, $query, $body, $expectedStatus, $expectedId]) {
            $response = $controller->handle(new Request($method, $path, query: $query, body: $body));
            self::assertSame($expectedStatus, $response->status, sprintf('Failed status for %s %s', $method, $path));
            self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type'] ?? null);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);

            $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $data = $decoded['data'] ?? null;
            self::assertIsArray($data);

            $record = array_is_list($data) ? ($data[0] ?? null) : $data;
            self::assertIsArray($record);
            self::assertSame($expectedId, $record['id'] ?? null);
        }
    }

    public function testUnknownRouteMissingResourceAndInvalidJsonReturnProblemJson(): void
    {
        $controller = $this->createController();

        $unknown = $controller->handle(new Request('GET', '/api/v1/unknown'));
        self::assertSame(404, $unknown->status);
        self::assertSame('application/problem+json; charset=utf-8', $unknown->headers['Content-Type'] ?? null);

        $missing = $controller->handle(new Request('GET', '/api/v1/questions/nonexistent'));
        self::assertSame(404, $missing->status);

        $badJson = $controller->handle(new Request('POST', '/api/v1/questions', body: '{not-json'));
        self::assertSame(400, $badJson->status);
        self::assertSame('application/problem+json; charset=utf-8', $badJson->headers['Content-Type'] ?? null);
    }
}
