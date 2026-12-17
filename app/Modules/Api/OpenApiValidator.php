<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Validates OpenAPI 3.1 documents and detects route/operation drift against ApiV1RouteRegistry (API-001).
 */
final class OpenApiValidator
{
    /**
     * @var list<string>
     */
    private const REQUIRED_SCHEMAS = ['Question', 'Answer', 'Clarification', 'Topic', 'SearchResult', 'ProblemDetails'];

    /**
     * Validate structural conformance of a decoded OpenAPI 3.1 document.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string> Validation error messages (empty when valid).
     */
    public function validateDocument(array $document): array
    {
        $errors = [];

        $version = $document['openapi'] ?? null;

        if (!is_string($version) || !str_starts_with($version, '3.1.')) {
            $errors[] = 'Field "openapi" must specify an OpenAPI 3.1.x version.';
        }

        $info = $document['info'] ?? null;

        if (!is_array($info) || !is_string($info['title'] ?? null) || !is_string($info['version'] ?? null)) {
            $errors[] = 'Field "info" must declare string "title" and "version".';
        }

        $paths = $document['paths'] ?? null;

        if (!is_array($paths) || $paths === []) {
            $errors[] = 'Field "paths" must be a non-empty object.';
        } else {
            foreach ($paths as $pathKey => $pathItem) {
                if (!is_string($pathKey) || !str_starts_with($pathKey, '/api/v1/')) {
                    $errors[] = sprintf('Path "%s" must be versioned under /api/v1/.', (string) $pathKey);
                    continue;
                }

                if (!is_array($pathItem)) {
                    $errors[] = sprintf('Path item for "%s" must be an object.', $pathKey);
                    continue;
                }

                foreach ($pathItem as $method => $operation) {
                    if (!is_string($method) || !is_array($operation)) {
                        continue;
                    }

                    if (!is_string($operation['operationId'] ?? null) || trim($operation['operationId']) === '') {
                        $errors[] = sprintf('Operation %s %s is missing operationId.', strtoupper($method), $pathKey);
                    }

                    if (!is_array($operation['responses'] ?? null) || $operation['responses'] === []) {
                        $errors[] = sprintf('Operation %s %s is missing responses.', strtoupper($method), $pathKey);
                    }
                }
            }
        }

        $components = $document['components'] ?? null;
        $schemas = is_array($components) && is_array($components['schemas'] ?? null) ? $components['schemas'] : [];

        foreach (self::REQUIRED_SCHEMAS as $schemaName) {
            if (!isset($schemas[$schemaName]) || !is_array($schemas[$schemaName])) {
                $errors[] = sprintf('Missing required component schema "%s".', $schemaName);
            }
        }

        return $errors;
    }

    /**
     * Detect bidirectional drift between a decoded OpenAPI 3.1 document and the route registry.
     *
     * @param array<string, mixed>     $document
     * @param list<ApiRouteDefinition> $routes
     *
     * @return list<string> Drift findings (empty when spec and routes match exactly).
     */
    public function detectDrift(array $document, array $routes): array
    {
        $errors = [];
        $specOps = [];
        $paths = is_array($document['paths'] ?? null) ? $document['paths'] : [];

        foreach ($paths as $path => $methods) {
            if (!is_string($path) || !is_array($methods)) {
                continue;
            }

            foreach ($methods as $method => $op) {
                if (!is_string($method) || !is_array($op)) {
                    continue;
                }

                $key = strtoupper($method) . ' ' . $path;
                $specOps[$key] = is_string($op['operationId'] ?? null) ? $op['operationId'] : '';
            }
        }

        $codeOps = [];

        foreach ($routes as $route) {
            $key = strtoupper($route->method) . ' ' . $route->path;
            $codeOps[$key] = $route->operationId;

            if (!array_key_exists($key, $specOps)) {
                $errors[] = sprintf('Route "%s" (%s) is missing from OpenAPI document.', $key, $route->operationId);
            } elseif ($specOps[$key] !== $route->operationId) {
                $errors[] = sprintf(
                    'OperationId drift on "%s": code="%s", spec="%s".',
                    $key,
                    $route->operationId,
                    $specOps[$key],
                );
            }
        }

        foreach ($specOps as $key => $opId) {
            if (!array_key_exists($key, $codeOps)) {
                $errors[] = sprintf('OpenAPI operation "%s" (%s) does not exist in ApiV1RouteRegistry.', $key, $opId);
            }
        }

        return $errors;
    }
}
