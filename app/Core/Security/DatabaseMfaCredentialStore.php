<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for MFA credentials and recovery codes.
 */
final class DatabaseMfaCredentialStore implements MfaCredentialStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function credential(string $userId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT secret_envelope, last_used_time_step, confirmed_at FROM mfa_credentials WHERE user_id = ?',
            [$userId]
        );

        if ($row === null) {
            return null;
        }

        return [
            'envelope' => (string) $row['secret_envelope'],
            'lastStep' => (int) ($row['last_used_time_step'] ?? 0),
            'confirmedAt' => $row['confirmed_at'] === null
                ? null
                : (strtotime((string) $row['confirmed_at']) ?: null),
        ];
    }

    public function saveEnrolment(string $userId, string $envelope): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->execute(
            'INSERT INTO mfa_credentials (user_id, secret_envelope, last_used_time_step, confirmed_at, created_at, updated_at) '
            . 'VALUES (?, ?, 0, NULL, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE secret_envelope = VALUES(secret_envelope), last_used_time_step = 0, '
            . 'confirmed_at = NULL, updated_at = VALUES(updated_at)',
            [$userId, $envelope, $now, $now]
        );
    }

    public function advanceStep(string $userId, int $timeStep): bool
    {
        return $this->connection->execute(
            'UPDATE mfa_credentials SET last_used_time_step = ?, confirmed_at = COALESCE(confirmed_at, ?), updated_at = ? '
            . 'WHERE user_id = ? AND last_used_time_step < ?',
            [$timeStep, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $userId, $timeStep]
        ) > 0;
    }

    public function replaceRecoveryCodes(string $userId, array $codeHashes): void
    {
        $this->connection->execute('DELETE FROM mfa_recovery_codes WHERE user_id = ?', [$userId]);

        $now = gmdate('Y-m-d H:i:s');

        foreach ($codeHashes as $hash) {
            $this->connection->execute(
                'INSERT INTO mfa_recovery_codes (user_id, code_hash, used_at, created_at) VALUES (?, ?, NULL, ?)',
                [$userId, $hash, $now]
            );
        }
    }

    public function consumeRecoveryCode(string $userId, string $codeHash): bool
    {
        return $this->connection->execute(
            'UPDATE mfa_recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [gmdate('Y-m-d H:i:s'), $userId, $codeHash]
        ) > 0;
    }

    public function unusedRecoveryCodes(string $userId): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT code_hash FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NULL',
            [$userId]
        );

        return array_map(static fn (array $row): string => (string) $row['code_hash'], $rows);
    }
}
