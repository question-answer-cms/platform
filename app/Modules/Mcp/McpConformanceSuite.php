<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Http\Request;

/**
 * Automated conformance suite verifying `StreamableHttpTransport` and registered MCP
 * handlers against pinned MCP specification `2025-03-26` (ADR 0008, MCP-006).
 */
final class McpConformanceSuite
{
    /**
     * Run all pinned-version protocol and transport conformance checks against `$transport`.
     */
    public function run(
        StreamableHttpTransport $transport,
        string $trustedOrigin = 'https://qa.example',
        string $host = 'qa.example',
    ): McpConformanceReport {
        $results = [
            $this->checkGetRejectedWith405($transport, $host),
            $this->checkUnsupportedContentTypeRejected($transport, $host),
            $this->checkUntrustedOriginRejected($transport, $host),
            $this->checkInitializeNegotiationAndHeaders($transport, $trustedOrigin, $host),
            $this->checkUnsupportedProtocolVersionRejected($transport, $host),
            $this->checkInitializedNotificationReturns202($transport, $host),
            $this->checkPingReturnsEmptyObject($transport, $host),
            $this->checkParseErrorAndUnknownMethod($transport, $host),
            $this->checkToolsListSchemaConformance($transport, $host),
            $this->checkResourcesListConformance($transport, $host),
        ];

        return new McpConformanceReport(McpProtocol::SPEC_VERSION, $results);
    }

    private function checkGetRejectedWith405(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(method: 'GET', path: '/mcp', host: $host));
        $allowHeader = $response->headers['Allow'] ?? '';
        $allowStr = is_string($allowHeader) ? $allowHeader : implode(', ', $allowHeader);
        $passed = $response->status === 405 && $allowStr === 'POST';

        return new McpConformanceResult(
            'SPEC-01',
            'GET /mcp is refused with 405 and Allow: POST (no persistent SSE stream)',
            $passed,
            sprintf('status=%d allow=%s', $response->status, $allowStr),
        );
    }

    private function checkUnsupportedContentTypeRejected(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: ['content-type' => 'text/plain'],
            body: '{}',
            host: $host,
        ));

        return new McpConformanceResult(
            'SPEC-02',
            'Non-JSON Content-Type is rejected with 415',
            $response->status === 415,
            sprintf('status=%d', $response->status),
        );
    }

    private function checkUntrustedOriginRejected(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                'origin' => 'https://attacker.invalid',
            ],
            body: '{"jsonrpc":"2.0","id":1,"method":"ping"}',
            host: $host,
        ));

        return new McpConformanceResult(
            'SPEC-03',
            'Untrusted Origin header is rejected with 403 (DNS-rebinding defense)',
            $response->status === 403,
            sprintf('status=%d', $response->status),
        );
    }

    private function checkInitializeNegotiationAndHeaders(
        StreamableHttpTransport $transport,
        string $trustedOrigin,
        string $host,
    ): McpConformanceResult {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => McpProtocol::SPEC_VERSION,
                'capabilities' => [],
                'clientInfo' => ['name' => 'conformance-suite', 'version' => '1.0.0'],
            ],
        ], JSON_THROW_ON_ERROR);

        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                'origin' => $trustedOrigin,
            ],
            body: $body,
            host: $host,
        ));

        $decoded = json_decode($response->body, true);
        $passed = $response->status === 200
            && ($response->headers[McpProtocol::HEADER_PROTOCOL_VERSION] ?? null) === McpProtocol::SPEC_VERSION
            && ($response->headers['Cache-Control'] ?? null) === 'no-store, private'
            && ($response->headers['X-Content-Type-Options'] ?? null) === 'nosniff'
            && is_array($decoded)
            && ($decoded['jsonrpc'] ?? null) === '2.0'
            && ($decoded['id'] ?? null) === 1
            && is_array($decoded['result'] ?? null)
            && ($decoded['result']['protocolVersion'] ?? null) === McpProtocol::SPEC_VERSION
            && is_array($decoded['result']['serverInfo'] ?? null)
            && is_array($decoded['result']['capabilities'] ?? null);

        return new McpConformanceResult(
            'SPEC-04',
            'initialize negotiates 2025-03-26 with serverInfo, capabilities, and hardened headers',
            $passed,
            sprintf('status=%d', $response->status),
        );
    }

    private function checkUnsupportedProtocolVersionRejected(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => [],
                'clientInfo' => ['name' => 'legacy-client', 'version' => '0.1.0'],
            ],
        ], JSON_THROW_ON_ERROR);

        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: ['content-type' => 'application/json'],
            body: $body,
            host: $host,
        ));

        $decoded = json_decode($response->body, true);
        $passed = is_array($decoded) && isset($decoded['error']['code']);

        return new McpConformanceResult(
            'SPEC-05',
            'Unsupported protocolVersion is rejected fail-closed',
            $passed,
            sprintf('status=%d', $response->status),
        );
    }

    private function checkInitializedNotificationReturns202(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                strtolower(McpProtocol::HEADER_PROTOCOL_VERSION) => McpProtocol::SPEC_VERSION,
            ],
            body: '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            host: $host,
        ));

        return new McpConformanceResult(
            'SPEC-06',
            'notifications/initialized notification returns 202 Accepted',
            $response->status === 202 && $response->body === '',
            sprintf('status=%d bodyLen=%d', $response->status, strlen($response->body)),
        );
    }

    private function checkPingReturnsEmptyObject(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                strtolower(McpProtocol::HEADER_PROTOCOL_VERSION) => McpProtocol::SPEC_VERSION,
            ],
            body: '{"jsonrpc":"2.0","id":"ping-1","method":"ping"}',
            host: $host,
        ));

        $decoded = json_decode($response->body, true);
        $passed = $response->status === 200
            && is_array($decoded)
            && ($decoded['id'] ?? null) === 'ping-1'
            && array_key_exists('result', $decoded);

        return new McpConformanceResult(
            'SPEC-07',
            'ping returns JSON-RPC 2.0 result with matching id',
            $passed,
            sprintf('status=%d', $response->status),
        );
    }

    private function checkParseErrorAndUnknownMethod(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $badJson = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: ['content-type' => 'application/json'],
            body: '{invalid-json',
            host: $host,
        ));
        $badDecoded = json_decode($badJson->body, true);

        $unknownMethod = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                strtolower(McpProtocol::HEADER_PROTOCOL_VERSION) => McpProtocol::SPEC_VERSION,
            ],
            body: '{"jsonrpc":"2.0","id":9,"method":"nonexistent/method"}',
            host: $host,
        ));
        $unknownDecoded = json_decode($unknownMethod->body, true);

        $passed = is_array($badDecoded)
            && ($badDecoded['error']['code'] ?? null) === McpProtocol::ERROR_PARSE
            && is_array($unknownDecoded)
            && ($unknownDecoded['error']['code'] ?? null) === McpProtocol::ERROR_METHOD_NOT_FOUND;

        return new McpConformanceResult(
            'SPEC-08',
            'Invalid JSON returns -32700 and unknown method returns -32601',
            $passed,
        );
    }

    private function checkToolsListSchemaConformance(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                strtolower(McpProtocol::HEADER_PROTOCOL_VERSION) => McpProtocol::SPEC_VERSION,
            ],
            body: '{"jsonrpc":"2.0","id":10,"method":"tools/list","params":{}}',
            host: $host,
        ));

        $decoded = json_decode($response->body, true);
        $tools = is_array($decoded) && is_array($decoded['result']['tools'] ?? null)
            ? $decoded['result']['tools']
            : null;

        $passed = $response->status === 200 && is_array($tools) && $tools !== [];

        if ($passed) {
            foreach ($tools as $tool) {
                if (
                    !is_array($tool)
                    || !is_string($tool['name'] ?? null)
                    || trim($tool['name']) === ''
                    || !is_string($tool['description'] ?? null)
                    || !is_array($tool['inputSchema'] ?? null)
                    || ($tool['inputSchema']['type'] ?? null) !== 'object'
                ) {
                    $passed = false;
                    break;
                }
            }
        }

        return new McpConformanceResult(
            'SPEC-09',
            'tools/list returns non-empty MCP tool descriptors with object inputSchema',
            $passed,
        );
    }

    private function checkResourcesListConformance(StreamableHttpTransport $transport, string $host): McpConformanceResult
    {
        $response = $transport->handle(new Request(
            method: 'POST',
            path: '/mcp',
            headers: [
                'content-type' => 'application/json',
                strtolower(McpProtocol::HEADER_PROTOCOL_VERSION) => McpProtocol::SPEC_VERSION,
            ],
            body: '{"jsonrpc":"2.0","id":11,"method":"resources/list","params":{}}',
            host: $host,
        ));

        $decoded = json_decode($response->body, true);
        $resources = is_array($decoded) && is_array($decoded['result']['resources'] ?? null)
            ? $decoded['result']['resources']
            : null;

        $passed = $response->status === 200 && is_array($resources);

        if ($passed) {
            foreach ($resources as $resource) {
                if (
                    !is_array($resource)
                    || !is_string($resource['uri'] ?? null)
                    || !is_string($resource['name'] ?? null)
                ) {
                    $passed = false;
                    break;
                }
            }
        }

        return new McpConformanceResult(
            'SPEC-10',
            'resources/list returns valid MCP resource descriptors',
            $passed,
        );
    }
}
