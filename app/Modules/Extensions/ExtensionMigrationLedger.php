<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Persistence ledger tracking applied namespaced extension migration versions (EXT-005).
 */
interface ExtensionMigrationLedger
{
    /**
     * Return applied namespaced versions for $extensionId in application order.
     *
     * @return list<string>
     */
    public function appliedVersions(string $extensionId): array;

    public function recordApplied(string $extensionId, string $namespacedVersion): void;

    public function recordRolledBack(string $extensionId, string $namespacedVersion): void;
}
