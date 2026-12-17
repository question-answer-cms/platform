<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Authoritative registry of /api/v1 routes (API-001).
 *
 * Kept in lockstep with docs/api/openapi-v1.json and verified by CI drift tests.
 */
final class ApiV1RouteRegistry
{
    /**
     * @return list<ApiRouteDefinition>
     */
    public static function routes(): array
    {
        return [
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/questions',
                operationId: 'listQuestions',
                summary: 'List published questions',
                requiredScope: 'questions:read',
                tag: 'Questions',
            ),
            new ApiRouteDefinition(
                method: 'POST',
                path: '/api/v1/questions',
                operationId: 'createQuestion',
                summary: 'Create a question',
                requiredScope: 'questions:write',
                tag: 'Questions',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/questions/{id}',
                operationId: 'getQuestion',
                summary: 'Get a question by stable ID',
                requiredScope: 'questions:read',
                tag: 'Questions',
            ),
            new ApiRouteDefinition(
                method: 'PATCH',
                path: '/api/v1/questions/{id}',
                operationId: 'updateQuestion',
                summary: 'Update a question by stable ID',
                requiredScope: 'questions:write',
                tag: 'Questions',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/questions/{id}/answers',
                operationId: 'listAnswers',
                summary: 'List answers for a question',
                requiredScope: 'answers:read',
                tag: 'Answers',
            ),
            new ApiRouteDefinition(
                method: 'POST',
                path: '/api/v1/questions/{id}/answers',
                operationId: 'createAnswer',
                summary: 'Create an answer on a question',
                requiredScope: 'answers:write',
                tag: 'Answers',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/answers/{id}',
                operationId: 'getAnswer',
                summary: 'Get an answer by stable ID',
                requiredScope: 'answers:read',
                tag: 'Answers',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/questions/{id}/clarifications',
                operationId: 'listClarifications',
                summary: 'List clarifications for a question',
                requiredScope: 'clarifications:read',
                tag: 'Clarifications',
            ),
            new ApiRouteDefinition(
                method: 'POST',
                path: '/api/v1/questions/{id}/clarifications',
                operationId: 'createClarification',
                summary: 'Create a clarification on a question',
                requiredScope: 'clarifications:write',
                tag: 'Clarifications',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/topics',
                operationId: 'listTopics',
                summary: 'List topics',
                requiredScope: 'topics:read',
                tag: 'Topics',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/topics/{slug}',
                operationId: 'getTopic',
                summary: 'Get a topic by slug',
                requiredScope: 'topics:read',
                tag: 'Topics',
            ),
            new ApiRouteDefinition(
                method: 'GET',
                path: '/api/v1/search',
                operationId: 'searchContent',
                summary: 'Search questions and answers',
                requiredScope: 'search:read',
                tag: 'Search',
            ),
        ];
    }

    /**
     * Match an HTTP method and normalized path against the /api/v1 route table.
     *
     * @return array{route: ApiRouteDefinition, params: array<string, string>}|null
     */
    public static function match(string $method, string $path): ?array
    {
        $upperMethod = strtoupper($method);
        $trimmed = rtrim($path, '/');
        $normalized = $trimmed === '' ? '/' : $trimmed;

        foreach (self::routes() as $route) {
            if ($route->method !== $upperMethod) {
                continue;
            }

            $params = self::matchPath($route->path, $normalized);

            if ($params !== null) {
                return ['route' => $route, 'params' => $params];
            }
        }

        return null;
    }

    /**
     * @return array<string, string>|null
     */
    private static function matchPath(string $template, string $path): ?array
    {
        $templateParts = explode('/', ltrim($template, '/'));
        $pathParts = explode('/', ltrim($path, '/'));

        if (count($templateParts) !== count($pathParts)) {
            return null;
        }

        $params = [];

        foreach ($templateParts as $index => $segment) {
            $actual = $pathParts[$index];

            if (str_starts_with($segment, '{') && str_ends_with($segment, '}')) {
                if ($actual === '') {
                    return null;
                }

                $name = substr($segment, 1, -1);
                $params[$name] = rawurldecode($actual);
            } elseif ($segment !== $actual) {
                return null;
            }
        }

        return $params;
    }
}
