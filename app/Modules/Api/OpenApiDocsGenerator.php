<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use InvalidArgumentException;

/**
 * Generates deterministic Markdown API reference documentation from docs/api/openapi-v1.json (API-006).
 */
final class OpenApiDocsGenerator
{
    /**
     * @param array<string, mixed> $document Decoded OpenAPI 3.1 document.
     */
    public function generateMarkdown(array $document): string
    {
        $info = is_array($document['info'] ?? null) ? $document['info'] : [];
        $title = is_string($info['title'] ?? null) && $info['title'] !== '' ? $info['title'] : 'REST API Reference';
        $version = is_string($info['version'] ?? null) ? $info['version'] : '1.0.0';
        $description = is_string($info['description'] ?? null) ? trim($info['description']) : '';

        $paths = is_array($document['paths'] ?? null) ? $document['paths'] : [];
        if ($paths === []) {
            throw new InvalidArgumentException('OpenAPI document must define at least one path.');
        }

        $lines = [
            '<!-- Generated from docs/api/openapi-v1.json by OpenApiDocsGenerator. Do not edit by hand. -->',
            '',
            sprintf('# %s (v%s)', $title, $version),
            '',
        ];

        if ($description !== '') {
            $lines[] = $description;
            $lines[] = '';
        }

        $lines[] = '## Operations';
        $lines[] = '';
        $lines[] = '| Method | Path | Operation ID | Summary | Responses |';
        $lines[] = '| --- | --- | --- | --- | --- |';

        $pathKeys = array_keys($paths);
        sort($pathKeys);

        /** @var list<array{method: string, path: string, operation: array<string, mixed>}> $detailed */
        $detailed = [];

        foreach ($pathKeys as $path) {
            if (!is_string($path) || !is_array($paths[$path])) {
                continue;
            }

            $methods = array_keys($paths[$path]);
            sort($methods);

            foreach ($methods as $method) {
                if (!is_string($method) || !is_array($paths[$path][$method])) {
                    continue;
                }

                /** @var array<string, mixed> $op */
                $op = $paths[$path][$method];
                $upper = strtoupper($method);
                $opId = is_string($op['operationId'] ?? null) ? $op['operationId'] : '';
                $summary = is_string($op['summary'] ?? null) ? $op['summary'] : '';
                $responses = is_array($op['responses'] ?? null) ? array_map('strval', array_keys($op['responses'])) : [];
                sort($responses);

                $lines[] = sprintf(
                    '| `%s` | `%s` | `%s` | %s | %s |',
                    $upper,
                    $path,
                    $opId,
                    $summary,
                    implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $responses)),
                );

                $detailed[] = ['method' => $upper, 'path' => $path, 'operation' => $op];
            }
        }

        $lines[] = '';
        $lines[] = '## Operation Details';
        $lines[] = '';

        foreach ($detailed as $entry) {
            $op = $entry['operation'];
            $opId = is_string($op['operationId'] ?? null) ? $op['operationId'] : '';
            $summary = is_string($op['summary'] ?? null) ? $op['summary'] : '';

            $lines[] = sprintf('### `%s %s` (`%s`)', $entry['method'], $entry['path'], $opId);
            $lines[] = '';
            if ($summary !== '') {
                $lines[] = $summary;
                $lines[] = '';
            }

            $params = is_array($op['parameters'] ?? null) ? $op['parameters'] : [];
            if ($params !== []) {
                $lines[] = '**Parameters:**';
                foreach ($params as $param) {
                    if (!is_array($param)) {
                        continue;
                    }
                    $name = is_string($param['name'] ?? null) ? $param['name'] : '';
                    $in = is_string($param['in'] ?? null) ? $param['in'] : '';
                    $required = ($param['required'] ?? false) === true ? 'required' : 'optional';
                    $lines[] = sprintf('- `%s` (%s, %s)', $name, $in, $required);
                }
                $lines[] = '';
            }
        }

        $components = is_array($document['components'] ?? null) ? $document['components'] : [];
        $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
        if ($schemas !== []) {
            $lines[] = '## Schemas';
            $lines[] = '';
            $schemaNames = array_keys($schemas);
            sort($schemaNames);

            foreach ($schemaNames as $name) {
                if (!is_string($name) || !is_array($schemas[$name])) {
                    continue;
                }
                $schema = $schemas[$name];
                $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
                $requiredFields = is_array($schema['required'] ?? null) ? $schema['required'] : [];
                $lines[] = sprintf('### `%s`', $name);
                $lines[] = '';
                if ($props !== []) {
                    $propNames = array_keys($props);
                    sort($propNames);
                    foreach ($propNames as $propName) {
                        if (!is_string($propName) || !is_array($props[$propName])) {
                            continue;
                        }
                        $type = is_string($props[$propName]['type'] ?? null) ? $props[$propName]['type'] : 'mixed';
                        $req = in_array($propName, $requiredFields, true) ? 'required' : 'optional';
                        $lines[] = sprintf('- `%s`: `%s` (%s)', $propName, $type, $req);
                    }
                    $lines[] = '';
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }
}
