<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Security;

use QuestionAnswer\Core\Security\MfaCredentialStore;

/**
 * In-memory MFA credentials, mirroring the atomic semantics of the SQL store.
 */
final class InMemoryMfaCredentialStore implements MfaCredentialStore
{
    /**
     * @var array<string, array{envelope: string, lastStep: int, confirmedAt: int|null}>
     */
    private array $credentials = [];

    /**
     * @var array<string, array<string, bool>>
     */
    private array $recovery = [];

    public function credential(string $userId): ?array
    {
        return $this->credentials[$userId] ?? null;
    }

    public function saveEnrolment(string $userId, string $envelope): void
    {
        $this->credentials[$userId] = ['envelope' => $envelope, 'lastStep' => 0, 'confirmedAt' => null];
    }

    public function advanceStep(string $userId, int $timeStep): bool
    {
        $credential = $this->credentials[$userId] ?? null;

        if ($credential === null || $credential['lastStep'] >= $timeStep) {
            return false;
        }

        $credential['lastStep'] = $timeStep;
        $credential['confirmedAt'] ??= time();
        $this->credentials[$userId] = $credential;

        return true;
    }

    public function replaceRecoveryCodes(string $userId, array $codeHashes): void
    {
        $this->recovery[$userId] = [];

        foreach ($codeHashes as $hash) {
            $this->recovery[$userId][$hash] = false;
        }
    }

    public function consumeRecoveryCode(string $userId, string $codeHash): bool
    {
        if (!isset($this->recovery[$userId][$codeHash]) || $this->recovery[$userId][$codeHash]) {
            return false;
        }

        $this->recovery[$userId][$codeHash] = true;

        return true;
    }

    public function unusedRecoveryCodes(string $userId): array
    {
        $unused = [];

        foreach ($this->recovery[$userId] ?? [] as $hash => $used) {
            if (!$used) {
                $unused[] = $hash;
            }
        }

        return $unused;
    }
}
