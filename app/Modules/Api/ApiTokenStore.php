<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Persistence boundary for hashed API tokens (API-002).
 */
interface ApiTokenStore
{
    public function save(ApiTokenRecord $record): void;

    public function findByHash(string $tokenHash): ?ApiTokenRecord;

    public function revoke(string $tokenId, int $revokedAt): bool;
}
