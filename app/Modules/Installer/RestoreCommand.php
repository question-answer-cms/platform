<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * CLI-invokable restore command that verifies and restores a pre-update backup (UPD-003).
 */
final class RestoreCommand
{
    public function __construct(
        private readonly UpdateBackupService $backups = new UpdateBackupService(),
    ) {
    }

    /**
     * @return array{exitCode: int, message: string, restoredFiles: int, restoredTables: int}
     */
    public function run(string $backupDir, string $appRoot, BackupDatabaseAdapter $db): array
    {
        try {
            $manifest = $this->backups->restoreBackup($backupDir, $appRoot, $db);

            return [
                'exitCode' => 0,
                'message' => sprintf(
                    'Restored backup %s (%d files, %d tables).',
                    $manifest->backupId,
                    count($manifest->files),
                    count($manifest->tables),
                ),
                'restoredFiles' => count($manifest->files),
                'restoredTables' => count($manifest->tables),
            ];
        } catch (BackupException $e) {
            return [
                'exitCode' => 1,
                'message' => $e->getMessage(),
                'restoredFiles' => 0,
                'restoredTables' => 0,
            ];
        }
    }
}
