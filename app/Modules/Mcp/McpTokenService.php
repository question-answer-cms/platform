<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use InvalidArgumentException;

/**
 * Issues, authenticates (by SHA-256 hash), and revokes scoped expiring MCP tokens (MCP-003, SEC-E-04).
 */
final class McpTokenService
{
    public const TOKEN_PREFIX = 'qamcp_';
    public const MAX_TTL_SECONDS = 31536000;
    private const SCOPE_PATTERN = '/^[a-z0-9][a-z0-9:._-]{1,63}$/';

    public function __construct(
        private readonly McpTokenStore $store,
    ) {
    }

    /**
     * @param list<string> $roles
     * @param list<string> $scopes
     */
    public function issue(
        string $userId,
        array $roles,
        array $scopes,
        int $ttlSeconds,
        string $label = '',
        ?int $now = null,
    ): IssuedMcpToken {
        $normalizedUserId = trim($userId);

        if ($normalizedUserId === '') {
            throw new InvalidArgumentException('MCP token userId must be non-empty.');
        }

        if ($scopes === []) {
            throw new InvalidArgumentException('MCP token must declare at least one scope.');
        }

        $normalizedScopes = [];
        foreach ($scopes as $scope) {
            $trimmedScope = trim($scope);
            if ($trimmedScope === '' || preg_match(self::SCOPE_PATTERN, $trimmedScope) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid MCP token scope "%s".', $scope));
            }
            if (!in_array($trimmedScope, $normalizedScopes, true)) {
                $normalizedScopes[] = $trimmedScope;
            }
        }

        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException(
                sprintf('MCP token TTL must be between 1 and %d seconds.', self::MAX_TTL_SECONDS),
            );
        }

        $issuedAt = $now ?? time();
        $tokenId = 'mcptok_' . bin2hex(random_bytes(12));
        $plainText = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainText);

        $record = new McpTokenRecord(
            tokenId: $tokenId,
            userId: $normalizedUserId,
            roles: $roles,
            tokenHash: $tokenHash,
            scopes: $normalizedScopes,
            createdAt: $issuedAt,
            expiresAt: $issuedAt + $ttlSeconds,
            revokedAt: null,
            label: trim($label),
        );

        $this->store->save($record);

        return new IssuedMcpToken($record, $plainText);
    }

    public function authenticate(string $plainTextToken, ?int $now = null): McpTokenAuthenticationResult
    {
        $trimmed = trim($plainTextToken);

        if ($trimmed === '' || !str_starts_with($trimmed, self::TOKEN_PREFIX)) {
            return new McpTokenAuthenticationResult(McpTokenAuthenticationResult::STATUS_INVALID);
        }

        $candidateHash = hash('sha256', $trimmed);
        $record = $this->store->findByHash($candidateHash);

        if ($record === null || !hash_equals($record->tokenHash, $candidateHash)) {
            return new McpTokenAuthenticationResult(McpTokenAuthenticationResult::STATUS_INVALID);
        }

        if ($record->isRevoked()) {
            return new McpTokenAuthenticationResult(
                status: McpTokenAuthenticationResult::STATUS_REVOKED,
                record: $record,
            );
        }

        $currentTime = $now ?? time();

        if ($record->isExpired($currentTime)) {
            return new McpTokenAuthenticationResult(
                status: McpTokenAuthenticationResult::STATUS_EXPIRED,
                record: $record,
            );
        }

        return new McpTokenAuthenticationResult(
            status: McpTokenAuthenticationResult::STATUS_VALID,
            record: $record,
            actor: $record->toActor(),
        );
    }

    public function revoke(string $tokenId, ?int $now = null): bool
    {
        return $this->store->revoke($tokenId, $now ?? time());
    }
}
