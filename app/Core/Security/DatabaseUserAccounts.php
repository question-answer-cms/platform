<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The database adapter for user accounts.
 *
 * It does one thing: translate the three operations authentication needs into SQL. The services
 * above it hold the behaviour, which is why they are tested without a database.
 */
final class DatabaseUserAccounts implements UserAccounts
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function findByEmail(string $email): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT id, email, display_name, password_hash, status FROM users WHERE email = ?',
            [$email]
        );

        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'email' => (string) $row['email'],
            'display_name' => (string) $row['display_name'],
            'password_hash' => $row['password_hash'] === null ? null : (string) $row['password_hash'],
            'status' => (string) $row['status'],
        ];
    }

    public function create(array $user): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->execute(
            'INSERT INTO users (id, email, display_name, password_hash, status, locale, mfa_required, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)',
            [
                $user['id'],
                $user['email'],
                $user['display_name'],
                $user['password_hash'],
                $user['status'],
                $user['locale'],
                $now,
                $now,
            ]
        );
    }

    public function updatePasswordHash(string $userId, string $passwordHash): void
    {
        $this->connection->execute(
            'UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?',
            [$passwordHash, gmdate('Y-m-d H:i:s'), $userId]
        );
    }
}
