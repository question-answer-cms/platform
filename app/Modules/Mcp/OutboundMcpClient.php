<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use JsonException;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use RuntimeException;

/**
 * Optional outbound MCP Streamable HTTP client with SSRF protections and explicit write approval (MCP-005, SEC-E-05).
 *
 * Off by default. Connects only to administrator-configured HTTPS servers through
 * OutboundHttpClient (SEC-C-05), rejects private/loopback/link-local/metadata endpoints
 * fail-closed, marks all remote tool output as untrusted data, and blocks any local
 * write derived from remote output unless an authenticated actor explicitly approves it.
 */
final class OutboundMcpClient
{
    /** @var array<string, RemoteMcpServerConfig> */
    private array $servers = [];

    /**
     * @param list<RemoteMcpServerConfig> $servers Administrator-configured remote MCP servers.
     */
    public function __construct(
        private readonly OutboundHttpClient $httpClient,
        private readonly bool $enabled = false,
        array $servers = [],
    ) {
        foreach ($servers as $server) {
            $this->servers[$server->serverId] = $server;
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Invoke a remote MCP tool on an administrator-configured server over Streamable HTTP (2025-03-26).
     *
     * @param array<string, mixed> $arguments
     */
    public function callTool(string $serverId, string $toolName, array $arguments = []): RemoteMcpToolResult
    {
        if (!$this->enabled) {
            throw new RuntimeException('Outbound MCP client is disabled by default.');
        }

        if (!isset($this->servers[$serverId])) {
            throw new RuntimeException(
                sprintf('Remote MCP server "%s" is not configured by an administrator.', $serverId),
            );
        }

        $server = $this->servers[$serverId];

        if (!$server->enabled) {
            throw new RuntimeException(
                sprintf('Remote MCP server "%s" is disabled.', $serverId),
            );
        }

        if (trim($toolName) === '' || !$server->allowsTool($toolName)) {
            throw new RuntimeException(
                sprintf('Remote MCP tool "%s" is not permitted on server "%s".', $toolName, $serverId),
            );
        }

        $this->assertSafeEndpointUrl($server->endpointUrl);

        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Accept' => 'application/json',
            McpProtocol::HEADER_PROTOCOL_VERSION => McpProtocol::SPEC_VERSION,
        ];

        if ($server->authorizationHeader !== null && trim($server->authorizationHeader) !== '') {
            $headers['Authorization'] = trim($server->authorizationHeader);
        }

        $payload = [
            'jsonrpc' => McpProtocol::JSONRPC_VERSION,
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => $toolName,
                'arguments' => $arguments === [] ? (object) [] : $arguments,
            ],
        ];

        $response = $this->httpClient->send(
            method: 'POST',
            url: $server->endpointUrl,
            headers: $headers,
            body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            timeoutSec: $server->timeoutSeconds,
            maxBodyBytes: $server->maxResponseBytes,
        );

        if ($response->status < 200 || $response->status >= 300) {
            throw new RuntimeException(
                sprintf('Remote MCP server "%s" returned HTTP %d.', $serverId, $response->status),
            );
        }

        try {
            $decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException(sprintf('Remote MCP server "%s" returned malformed JSON.', $serverId));
        }

        if (!is_array($decoded) || isset($decoded['error'])) {
            throw new RuntimeException(sprintf('Remote MCP server "%s" returned an RPC error.', $serverId));
        }

        $rawText = $this->extractResultText($decoded['result'] ?? null);

        return new RemoteMcpToolResult($serverId, $toolName, $rawText);
    }

    /**
     * Gate any local write triggered after reading remote MCP tool output behind explicit actor approval (SEC-E-05).
     *
     * @template T
     * @param callable(RemoteMcpToolResult, ExplicitLocalWriteApproval): T $localWriteExecutor
     * @return T
     */
    public function executeApprovedLocalWrite(
        RemoteMcpToolResult $remoteResult,
        ?ExplicitLocalWriteApproval $approval,
        callable $localWriteExecutor,
    ): mixed {
        if ($approval === null || !$approval->explicitlyApproved) {
            throw new McpRpcException(
                McpProtocol::ERROR_FORBIDDEN,
                'Remote MCP tool output is untrusted and cannot cause a local write without explicit actor approval.',
                403,
            );
        }

        if (!$approval->actor->isAuthenticated()) {
            throw new McpRpcException(
                McpProtocol::ERROR_UNAUTHORIZED,
                'An authenticated actor must explicitly approve local writes derived from remote MCP output.',
                401,
            );
        }

        if (
            $approval->remoteServerId !== $remoteResult->serverId
            || !hash_equals($remoteResult->payloadSha256, $approval->approvedPayloadSha256)
        ) {
            throw new McpRpcException(
                McpProtocol::ERROR_FORBIDDEN,
                'Explicit actor approval does not match the remote MCP server or payload hash.',
                403,
            );
        }

        return $localWriteExecutor($remoteResult, $approval);
    }

    /**
     * Defense-in-depth SSRF URL check before invoking OutboundHttpClient (SEC-C-05, SEC-E-05).
     */
    public function assertSafeEndpointUrl(string $url): void
    {
        $parts = parse_url($url);

        if (!is_array($parts)) {
            throw new RuntimeException('Remote MCP endpoint URL is malformed.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme !== 'https') {
            throw new RuntimeException('Remote MCP endpoint URL must use https.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new RuntimeException('Remote MCP endpoint URL must not include credentials or fragments.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), " \t\n\r\0\x0B[]"));

        if ($host === '') {
            throw new RuntimeException('Remote MCP endpoint URL must specify a host.');
        }

        $blockedHostSuffixes = ['.localhost', '.local', '.internal'];
        if (
            $host === 'localhost'
            || $host === 'metadata.google.internal'
            || $host === 'metadata'
        ) {
            throw new RuntimeException(sprintf('Remote MCP host "%s" is blocked by SSRF policy.', $host));
        }

        foreach ($blockedHostSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new RuntimeException(sprintf('Remote MCP host "%s" is blocked by SSRF policy.', $host));
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublicIpAddress($host);
        }
    }

    private function assertPublicIpAddress(string $ip): void
    {
        // Reject IPv4-mapped IPv6 addresses pointing to private/loopback ranges
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mappedV4 = substr($ip, 7);
            if (filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $this->assertPublicIpAddress($mappedV4);
                return;
            }
        }

        $publicIp = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        );

        if ($publicIp === false) {
            throw new RuntimeException(sprintf('Remote MCP IP address "%s" is blocked by SSRF policy.', $ip));
        }

        // Explicitly block CGNAT 100.64.0.0/10 (RFC 6598) which PHP FILTER_FLAG_NO_PRIV_RANGE may allow
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
                throw new RuntimeException(sprintf('Remote MCP IP address "%s" is blocked by SSRF policy.', $ip));
            }
        }
    }

    private function extractResultText(mixed $result): string
    {
        if (is_array($result) && isset($result['content']) && is_array($result['content'])) {
            $chunks = [];
            foreach ($result['content'] as $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null)) {
                    $chunks[] = $item['text'];
                }
            }

            if ($chunks !== []) {
                return implode("\n", $chunks);
            }
        }

        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
