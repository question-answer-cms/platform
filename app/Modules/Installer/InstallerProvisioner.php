<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Persistence boundary for installer database testing, migration execution, and admin creation (INS-003).
 */
interface InstallerProvisioner
{
    /**
     * Verify database connectivity and credentials.
     *
     * @throws \RuntimeException On bad credentials or connection failure.
     */
    public function testConnection(DatabaseInstallConfig $db): void;

    /**
     * Apply all pending schema migrations and return the count applied.
     *
     * @throws \RuntimeException On migration failure.
     */
    public function runMigrations(DatabaseInstallConfig $db): int;

    /**
     * Create the first administrator account with a hashed password and return its user ID.
     *
     * @throws \RuntimeException On creation failure.
     */
    public function createFirstAdmin(
        DatabaseInstallConfig $db,
        string $email,
        string $handle,
        string $displayName,
        string $passwordHash,
    ): string;
}
