<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Modules\Mcp\McpJsonRpcRequest;
use QuestionAnswer\Modules\Mcp\McpMethodHandler;
use QuestionAnswer\Modules\Mcp\McpProtocol;
use QuestionAnswer\Modules\Mcp\McpServerInfo;
use QuestionAnswer\Modules\Mcp\StreamableHttpTransport;

/**
 * Verifies MCP-001 conformance against pinned MCP specification 2025-03-26 (ADR 0008):
 * ADR presence, Streamable HTTP POST-only transport, Origin validation, JSON-RPC 2.0
 * initialize/capability negotiation, notifications/initialized (202), ping, error codes,
 * and extensible method handler dispatch.
 */
final class ProtocolAdrAndTransportTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     */
    private function postMcp(
        string $body,
        array $headers = [],
        string $method = 'POST',
    ): Request {
        $merged = array_merge(['content-type' => 'application/json'], $headers);

        return new Request(
            method: $method,
            path: '/mcp',
            headers: $merged,
            body: $body,
            scheme: 'https',
            host: 'qa.example',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $raw): array
    {
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testAdr0008PinsSpecVersionStreamableHttpAndAuthModel(): void
    {
        $adrPath = dirname(__DIR__, 3) . '/docs/adr/0008-mcp-protocol-and-transport.md';
        self::assertFileExists($adrPath);

        $content = file_get_contents($adrPath);
        self::assertIsString($content);
        self::assertStringContainsString('Status: accepted', $content);
        self::assertStringContainsString(McpProtocol::SPEC_VERSION, $content);
        self::assertStringContainsString('Streamable HTTP', $content);
        self::assertStringContainsString('Authorizer', $content);
    }

    public function testInitializeNegotiatesPinnedVersionAndCapabilities(): void
    {
        $transport = new StreamableHttpTransport(new McpServerInfo(
            name: 'question-answer-cms',
            version: '0.6.0',
            supportsTools: true,
            supportsResources: true,
        ));

        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => McpProtocol::SPEC_VERSION,
                'capabilities' => [],
                'clientInfo' => ['name' => 'conformance-client', 'version' => '1.0.0'],
            ],
        ], JSON_THROW_ON_ERROR);

        $response = $transport->handle($this->postMcp($payload));

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type'] ?? null);
        self::assertSame(McpProtocol::SPEC_VERSION, $response->headers[McpProtocol::HEADER_PROTOCOL_VERSION] ?? null);
        self::assertSame('no-store, private', $response->headers['Cache-Control'] ?? null);

        $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('2.0', $decoded['jsonrpc'] ?? null);
        self::assertSame(1, $decoded['id'] ?? null);
        self::assertSame(McpProtocol::SPEC_VERSION, $decoded['result']['protocolVersion'] ?? null);
        self::assertSame('question-answer-cms', $decoded['result']['serverInfo']['name'] ?? null);
        self::assertArrayHasKey('tools', $decoded['result']['capabilities']);
        self::assertArrayHasKey('resources', $decoded['result']['capabilities']);
    }

    public function testUnsupportedProtocolVersionInInitializeOrHeaderIsRejected(): void
    {
        $transport = new StreamableHttpTransport();

        $badInit = json_encode([
            'jsonrpc' => '2.0',
            'id' => 'init-2',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2024-01-01',
                'clientInfo' => ['name' => 'old-client'],
            ],
        ], JSON_THROW_ON_ERROR);

        $resp = $transport->handle($this->postMcp($badInit));
        $decoded = json_decode($resp->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(McpProtocol::ERROR_INVALID_PARAMS, $decoded['error']['code'] ?? null);

        $badHeader = $transport->handle($this->postMcp(
            '{"jsonrpc":"2.0","id":2,"method":"ping"}',
            headers: ['mcp-protocol-version' => '1999-12-31'],
        ));
        self::assertSame(400, $badHeader->status);
    }

    public function testInitializedNotificationReturns202AndPingReturnsEmptyObject(): void
    {
        $transport = new StreamableHttpTransport();

        $notif = $transport->handle($this->postMcp(
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
        ));
        self::assertSame(202, $notif->status);
        self::assertSame('', $notif->body);

        $ping = $transport->handle($this->postMcp(
            '{"jsonrpc":"2.0","id":7,"method":"ping"}',
        ));
        self::assertSame(200, $ping->status);
        self::assertStringContainsString('"result":{}', $ping->body);
    }

    public function testRejectsGetSseUntrustedOriginWrongContentTypeAndBadJsonRpc(): void
    {
        $transport = new StreamableHttpTransport(allowedOrigins: ['https://trusted.example']);

        // GET SSE stream is rejected with 405 on shared hosting.
        $getResp = $transport->handle($this->postMcp('', method: 'GET'));
        self::assertSame(405, $getResp->status);
        self::assertSame('POST', $getResp->headers['Allow'] ?? null);

        // Untrusted Origin header is refused with 403 (DNS-rebinding defense).
        $badOrigin = $transport->handle($this->postMcp(
            '{"jsonrpc":"2.0","id":1,"method":"ping"}',
            headers: ['origin' => 'https://evil.example'],
        ));
        self::assertSame(403, $badOrigin->status);

        // Same-origin and allow-listed origin are accepted.
        $goodOrigin = $transport->handle($this->postMcp(
            '{"jsonrpc":"2.0","id":1,"method":"ping"}',
            headers: ['origin' => 'https://trusted.example'],
        ));
        self::assertSame(200, $goodOrigin->status);

        // Non-JSON Content-Type returns 415.
        $wrongType = $transport->handle($this->postMcp(
            '{"jsonrpc":"2.0","id":1,"method":"ping"}',
            headers: ['content-type' => 'text/plain'],
        ));
        self::assertSame(415, $wrongType->status);

        // Malformed JSON returns -32700.
        $parseErr = $transport->handle($this->postMcp('{broken'));
        self::assertSame(400, $parseErr->status);
        $parseBody = $this->decodeJson($parseErr->body);
        self::assertIsArray($parseBody['error'] ?? null);
        self::assertSame(McpProtocol::ERROR_PARSE, $parseBody['error']['code'] ?? null);

        // Wrong jsonrpc version returns -32600.
        $invalidReq = $transport->handle($this->postMcp('{"jsonrpc":"1.0","id":1,"method":"ping"}'));
        self::assertSame(400, $invalidReq->status);
        $invalidBody = $this->decodeJson($invalidReq->body);
        self::assertIsArray($invalidBody['error'] ?? null);
        self::assertSame(McpProtocol::ERROR_INVALID_REQUEST, $invalidBody['error']['code'] ?? null);

        // Unknown method returns -32601.
        $unknownMethod = $transport->handle($this->postMcp('{"jsonrpc":"2.0","id":3,"method":"unknown/op"}'));
        self::assertSame(200, $unknownMethod->status);
        $unknownBody = $this->decodeJson($unknownMethod->body);
        self::assertIsArray($unknownBody['error'] ?? null);
        self::assertSame(McpProtocol::ERROR_METHOD_NOT_FOUND, $unknownBody['error']['code'] ?? null);
    }

    public function testRegisteredMethodHandlerDispatchesSuccessfully(): void
    {
        $transport = new StreamableHttpTransport();
        $transport->registerHandler('tools/list', new class () implements McpMethodHandler {
            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                return ['tools' => [['name' => 'search_questions']]];
            }
        });

        $resp = $transport->handle($this->postMcp('{"jsonrpc":"2.0","id":9,"method":"tools/list"}'));
        self::assertSame(200, $resp->status);

        $decoded = json_decode($resp->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('search_questions', $decoded['result']['tools'][0]['name'] ?? null);
    }
}
