<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Auth\Actor;

/**
 * Immutable stored MCP bearer token metadata (SHA-256 hash only; never plaintext) (MCP-003).
 */
final readonly class McpTokenRecord
{
    /**
     * @param list<string> $roles
     * @param list<string> $scopes
     */
    public function __construct(
        public string $tokenId,
        public string $userId,
        public array $roles,
        public string $tokenHash,
        public array $scopes,
        public int $createdAt,
        public int $expiresAt,
        public ?int $revokedAt = null,
        public string $label = '',
    ) {
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function toActor(): Actor
    {
        return new Actor(
            userId: $this->userId,
            state: Actor::STATE_AUTHENTICATED,
            roles: $this->roles,
            tokenScopes: $this->scopes,
        );
    }

    public function withRevokedAt(int $revokedAt): self
    {
        return new self(
            tokenId: $this->tokenId,
            userId: $this->userId,
            roles: $this->roles,
            tokenHash: $this->tokenHash,
            scopes: $this->scopes,
            createdAt: $this->createdAt,
            expiresAt: $this->expiresAt,
            revokedAt: $revokedAt,
            label: $this->label,
        );
    }
}
