<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Immutable persisted API token record storing only the SHA-256 hash (API-002, SEC-A-06).
 */
final readonly class ApiTokenRecord
{
    /**
     * @param list<string> $scopes
     * @param list<string> $roles
     */
    public function __construct(
        public string $id,
        public string $userId,
        public string $tokenHash,
        public array $scopes,
        public array $roles,
        public int $expiresAt,
        public ?int $revokedAt = null,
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

    public function hasScope(string $requiredScope): bool
    {
        return in_array('*', $this->scopes, true) || in_array($requiredScope, $this->scopes, true);
    }
}
