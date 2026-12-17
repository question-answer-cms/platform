<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Http\Response;

/**
 * Immutable cached response entry for an Idempotency-Key mutation (API-004).
 */
final readonly class IdempotencyRecord
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public string $scopeKey,
        public string $requestHash,
        public int $status,
        public string $body,
        public array $headers,
        public int $createdAt,
        public int $expiresAt,
    ) {
    }

    public function isExpired(int $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function toReplayResponse(): Response
    {
        return (new Response(
            status: $this->status,
            body: $this->body,
            headers: $this->headers,
        ))->withHeader('Idempotency-Replayed', 'true');
    }
}
