<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Detects backwards-incompatible breaking changes between a baseline OpenAPI v1 contract
 * and a candidate OpenAPI v1 document so breaking v1 changes fail CI (API-006).
 */
final class OpenApiBreakingChangeDetector
{
    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $candidate
     *
     * @return list<string> Breaking change descriptions (empty when backwards-compatible).
     */
    public function detect(array $baseline, array $candidate): array
    {
        $breaking = [];

        $basePaths = is_array($baseline['paths'] ?? null) ? $baseline['paths'] : [];
        $candPaths = is_array($candidate['paths'] ?? null) ? $candidate['paths'] : [];

        foreach ($basePaths as $path => $baseMethods) {
            if (!is_string($path) || !is_array($baseMethods)) {
                continue;
            }

            if (!isset($candPaths[$path]) || !is_array($candPaths[$path])) {
                $breaking[] = sprintf('Removed path "%s".', $path);
                continue;
            }

            foreach ($baseMethods as $method => $baseOp) {
                if (!is_string($method) || !is_array($baseOp)) {
                    continue;
                }

                $upper = strtoupper($method);
                if (!isset($candPaths[$path][$method]) || !is_array($candPaths[$path][$method])) {
                    $breaking[] = sprintf('Removed operation "%s %s".', $upper, $path);
                    continue;
                }

                /** @var array<string, mixed> $baseOpTyped */
                $baseOpTyped = $baseOp;
                /** @var array<string, mixed> $candOpTyped */
                $candOpTyped = $candPaths[$path][$method];

                $this->compareOperations($upper, $path, $baseOpTyped, $candOpTyped, $breaking);
            }
        }

        $baseSchemas = $this->extractSchemas($baseline);
        $candSchemas = $this->extractSchemas($candidate);

        foreach ($baseSchemas as $name => $baseSchema) {
            if (!isset($candSchemas[$name])) {
                $breaking[] = sprintf('Removed component schema "%s".', $name);
                continue;
            }

            $this->compareSchemas($name, $baseSchema, $candSchemas[$name], $breaking);
        }

        return $breaking;
    }

    /**
     * @param array<string, mixed> $baseOp
     * @param array<string, mixed> $candOp
     * @param list<string>         $breaking
     */
    private function compareOperations(
        string $method,
        string $path,
        array $baseOp,
        array $candOp,
        array &$breaking,
    ): void {
        $baseOpId = is_string($baseOp['operationId'] ?? null) ? $baseOp['operationId'] : '';
        $candOpId = is_string($candOp['operationId'] ?? null) ? $candOp['operationId'] : '';

        if ($baseOpId !== '' && $baseOpId !== $candOpId) {
            $breaking[] = sprintf(
                'Changed operationId on "%s %s" from "%s" to "%s".',
                $method,
                $path,
                $baseOpId,
                $candOpId,
            );
        }

        $baseResponses = is_array($baseOp['responses'] ?? null) ? $baseOp['responses'] : [];
        $candResponses = is_array($candOp['responses'] ?? null) ? $candOp['responses'] : [];

        foreach (array_keys($baseResponses) as $statusCode) {
            $code = (string) $statusCode;
            if (!array_key_exists($statusCode, $candResponses) && !array_key_exists($code, $candResponses)) {
                $breaking[] = sprintf('Removed response "%s" from "%s %s".', $code, $method, $path);
            }
        }

        $baseParams = $this->indexParameters($baseOp['parameters'] ?? null);
        $candParams = $this->indexParameters($candOp['parameters'] ?? null);

        foreach ($baseParams as $paramKey => $baseParam) {
            if (!isset($candParams[$paramKey])) {
                $breaking[] = sprintf('Removed parameter "%s" from "%s %s".', $paramKey, $method, $path);
            }
        }

        foreach ($candParams as $paramKey => $candParam) {
            $wasRequired = isset($baseParams[$paramKey]) && ($baseParams[$paramKey]['required'] ?? false) === true;
            $isRequired = ($candParam['required'] ?? false) === true;

            if ($isRequired && !$wasRequired) {
                $breaking[] = sprintf('Added required parameter "%s" to "%s %s".', $paramKey, $method, $path);
            }
        }
    }

    /**
     * @param array<string, mixed> $baseSchema
     * @param array<string, mixed> $candSchema
     * @param list<string>         $breaking
     */
    private function compareSchemas(
        string $schemaName,
        array $baseSchema,
        array $candSchema,
        array &$breaking,
    ): void {
        $baseProps = is_array($baseSchema['properties'] ?? null) ? $baseSchema['properties'] : [];
        $candProps = is_array($candSchema['properties'] ?? null) ? $candSchema['properties'] : [];

        foreach ($baseProps as $propName => $baseProp) {
            if (!is_string($propName) || !is_array($baseProp)) {
                continue;
            }

            if (!isset($candProps[$propName]) || !is_array($candProps[$propName])) {
                $breaking[] = sprintf('Removed property "%s" from schema "%s".', $propName, $schemaName);
                continue;
            }

            $baseType = $baseProp['type'] ?? null;
            $candType = $candProps[$propName]['type'] ?? null;
            if ($baseType !== $candType) {
                $breaking[] = sprintf(
                    'Changed type of "%s.%s" from "%s" to "%s".',
                    $schemaName,
                    $propName,
                    is_string($baseType) ? $baseType : 'unknown',
                    is_string($candType) ? $candType : 'unknown',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private function extractSchemas(array $document): array
    {
        $components = is_array($document['components'] ?? null) ? $document['components'] : [];
        $raw = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        $out = [];

        foreach ($raw as $name => $schema) {
            if (is_string($name) && is_array($schema)) {
                /** @var array<string, mixed> $schema */
                $out[$name] = $schema;
            }
        }

        return $out;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indexParameters(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $indexed = [];
        foreach ($raw as $param) {
            if (!is_array($param)) {
                continue;
            }
            $name = is_string($param['name'] ?? null) ? $param['name'] : '';
            $in = is_string($param['in'] ?? null) ? $param['in'] : '';
            if ($name !== '' && $in !== '') {
                /** @var array<string, mixed> $param */
                $indexed[$in . ':' . $name] = $param;
            }
        }

        return $indexed;
    }
}
