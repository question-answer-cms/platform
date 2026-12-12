<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database\Migrations;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * MFA credentials and recovery codes (SEC-007).
 *
 * The TOTP seed is stored as a SecretBox envelope, bound to the user id, never in plaintext: a dump
 * of this table must not let anyone generate valid second factors. Recovery codes are stored as
 * SHA-256 hashes — they are 128-bit random values, so a slow password hash would add latency without
 * adding resistance to a brute force that is already impossible.
 */
final class CreateMfaCredentials extends AbstractSchemaMigration
{
    public function version(): string
    {
        return '0019';
    }

    public function description(): string
    {
        return 'Create MFA credential and recovery code tables';
    }

    public function up(Connection $connection): void
    {
        $this->statements($connection, [
            <<<'SQL'
                CREATE TABLE mfa_credentials (
                    user_id BIGINT UNSIGNED NOT NULL,
                    secret_envelope VARBINARY(1024) NOT NULL,
                    last_used_time_step BIGINT NOT NULL DEFAULT 0,
                    confirmed_at DATETIME(6) NULL,
                    created_at DATETIME(6) NOT NULL,
                    updated_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (user_id),
                    CONSTRAINT mfa_credentials_user_fk FOREIGN KEY (user_id)
                        REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE mfa_recovery_codes (
                    user_id BIGINT UNSIGNED NOT NULL,
                    code_hash CHAR(64) NOT NULL COLLATE utf8mb4_bin,
                    used_at DATETIME(6) NULL,
                    created_at DATETIME(6) NOT NULL,
                    PRIMARY KEY (user_id, code_hash),
                    CONSTRAINT mfa_recovery_codes_user_fk FOREIGN KEY (user_id)
                        REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ]);
    }

    public function down(Connection $connection): void
    {
        $this->statements($connection, [
            'DROP TABLE IF EXISTS mfa_recovery_codes',
            'DROP TABLE IF EXISTS mfa_credentials',
        ]);
    }
}
