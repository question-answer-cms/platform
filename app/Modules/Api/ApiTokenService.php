<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use InvalidArgumentException;

/**
 * Issues, revokes, and verifies scoped, expiring API tokens stored exclusively as SHA-256 hashes (API-002).
 */
final class ApiTokenService
{
    private const MAX_TTL_SECONDS = 31536000;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly ApiTokenStore $store,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Issue a new scoped API token with a mandatory expiry; only the SHA-256 hash is persisted.
     *
     * @param list<string> $roles
     * @param list<string> $scopes
     */
    public function issue(
        string $userId,
        array $roles,
        array $scopes,
        int $ttlSeconds,
    ): IssuedApiToken {
        if (trim($userId) === '') {
            throw new InvalidArgumentException('API token requires a non-empty userId.');
        }

        $cleanScopes = [];

        foreach ($scopes as $scope) {
            $trimmed = trim($scope);

            if ($trimmed !== '' && !in_array($trimmed, $cleanScopes, true)) {
                $cleanScopes[] = $trimmed;
            }
        }

        if ($cleanScopes === []) {
            throw new InvalidArgumentException('API token must declare at least one scope.');
        }

        if ($ttlSeconds <= 0 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException('API token expiry TTL must be between 1 and 31536000 seconds.');
        }

        $now = ($this->clock)();
        $tokenId = 'tok_' . bin2hex(random_bytes(8));
        $plainText = 'qa_' . bin2hex(random_bytes(24));
        $hash = self::hashToken($plainText);

        $record = new ApiTokenRecord(
            id: $tokenId,
            userId: $userId,
            tokenHash: $hash,
            scopes: $cleanScopes,
            roles: array_values($roles),
            expiresAt: $now + $ttlSeconds,
        );

        $this->store->save($record);

        return new IssuedApiToken($record, $plainText);
    }

    public function revoke(string $tokenId): bool
    {
        return $this->store->revoke($tokenId, ($this->clock)());
    }

    /**
     * Verify a plaintext bearer token by SHA-256 hash, enforcing revocation and expiry.
     *
     * @throws ApiProblemException With RFC 9457 401 ProblemDocument when invalid, revoked, or expired.
     */
    public function authenticate(string $plainTextToken, ?string $instance = null): ApiTokenRecord
    {
        $trimmed = trim($plainTextToken);

        if ($trimmed === '') {
            throw new ApiProblemException(
                new ProblemDocument(
                    type: 'urn:question-answer:problem:token-missing',
                    title: 'Unauthorized',
                    status: 401,
                    detail: 'A valid Bearer API token is required.',
                    instance: $instance,
                ),
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        $candidateHash = self::hashToken($trimmed);
        $record = $this->store->findByHash($candidateHash);

        if ($record === null || !hash_equals($record->tokenHash, $candidateHash)) {
            throw new ApiProblemException(
                new ProblemDocument(
                    type: 'urn:question-answer:problem:token-invalid',
                    title: 'Unauthorized',
                    status: 401,
                    detail: 'The supplied API token is invalid.',
                    instance: $instance,
                ),
                ['WWW-Authenticate' => 'Bearer error="invalid_token"'],
            );
        }

        if ($record->isRevoked()) {
            throw new ApiProblemException(
                new ProblemDocument(
                    type: 'urn:question-answer:problem:token-revoked',
                    title: 'Unauthorized',
                    status: 401,
                    detail: 'The supplied API token has been revoked.',
                    instance: $instance,
                ),
                ['WWW-Authenticate' => 'Bearer error="invalid_token"'],
            );
        }

        if ($record->isExpired(($this->clock)())) {
            throw new ApiProblemException(
                new ProblemDocument(
                    type: 'urn:question-answer:problem:token-expired',
                    title: 'Unauthorized',
                    status: 401,
                    detail: 'The supplied API token has expired.',
                    instance: $instance,
                ),
                ['WWW-Authenticate' => 'Bearer error="invalid_token"'],
            );
        }

        return $record;
    }

    public static function hashToken(string $plainTextToken): string
    {
        return hash('sha256', $plainTextToken);
    }
}
