<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * Persistence for MFA credentials and recovery codes.
 *
 * The two operations that matter are **atomic**: advancing the TOTP replay floor and consuming a
 * recovery code. Both must lose a race to a concurrent request rather than win it, so they are
 * expressed as conditional updates whose affected-row count is the answer.
 */
interface MfaCredentialStore
{
    /**
     * @return array{envelope: string, lastStep: int, confirmedAt: int|null}|null
     */
    public function credential(string $userId): ?array;

    public function saveEnrolment(string $userId, string $envelope): void;

    /**
     * Atomically move the replay floor forward. Returns false when another request already did.
     */
    public function advanceStep(string $userId, int $timeStep): bool;

    /**
     * @param list<string> $codeHashes
     */
    public function replaceRecoveryCodes(string $userId, array $codeHashes): void;

    /**
     * Atomically consume one recovery code. Returns false when it was already used.
     */
    public function consumeRecoveryCode(string $userId, string $codeHash): bool;

    /**
     * @return list<string> Hashes of the codes that are still unused.
     */
    public function unusedRecoveryCodes(string $userId): array;
}
