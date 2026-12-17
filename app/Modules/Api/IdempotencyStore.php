<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Storage contract for 24-hour API mutation idempotency records (API-004).
 */
interface IdempotencyStore
{
    public function find(string $scopeKey): ?IdempotencyRecord;

    public function save(IdempotencyRecord $record): void;

    public function delete(string $scopeKey): void;

    public function purgeExpired(int $now): int;
}
