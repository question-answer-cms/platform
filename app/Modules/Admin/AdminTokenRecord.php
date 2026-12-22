<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable hashed API or MCP token record displayed in admin settings (ADMIN-007).
 *
 * Plaintext token secrets are never stored on this record; only the SHA-256 hash
 * and safe non-secret metadata are persisted.
 */
final readonly class AdminTokenRecord
{
    public const KIND_API = 'api';
    public const KIND_MCP = 'mcp';

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $tokenId,
        public string $kind,
        public string $label,
        public string $userId,
        public string $tokenHash,
        public array $scopes,
        public int $createdAt,
        public int $expiresAt,
        public ?int $revokedAt = null,
    ) {
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function withRevokedAt(int $revokedAt): self
    {
        return new self(
            tokenId: $this->tokenId,
            kind: $this->kind,
            label: $this->label,
            userId: $this->userId,
            tokenHash: $this->tokenHash,
            scopes: $this->scopes,
            createdAt: $this->createdAt,
            expiresAt: $this->expiresAt,
            revokedAt: $revokedAt,
        );
    }
}
