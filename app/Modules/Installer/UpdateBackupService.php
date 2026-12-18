<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use JsonException;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Creates checksum-verified file + database backups in bounded resumable steps into private storage,
 * and restores them fail-closed after verifying every checksum (UPD-003).
 */
final class UpdateBackupService
{
    private const ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';
    private const TABLE_PATTERN = '/^[A-Za-z0-9_]{1,64}$/';

    public function __construct(
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Initialize a new resumable backup directory inside private storage.
     *
     * @param list<string> $relativeFilesToBackup
     *
     * @throws BackupException
     */
    public function beginBackup(
        string $backupId,
        string $fromVersion,
        string $appRoot,
        array $relativeFilesToBackup,
        BackupDatabaseAdapter $db,
        string $privateBackupsDir,
        int $now,
    ): BackupManifest {
        if (preg_match(self::ID_PATTERN, $backupId) !== 1) {
            throw BackupException::because(BackupException::REASON_INVALID_PATH, 'invalid backup ID');
        }

        $cleanFiles = [];
        foreach ($relativeFilesToBackup as $rel) {
            $cleanFiles[] = $this->validateRelativePath($rel);
        }
        $cleanFiles = array_values(array_unique($cleanFiles));
        sort($cleanFiles);

        $tables = $db->listTables();
        foreach ($tables as $table) {
            if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
                throw BackupException::because(BackupException::REASON_INVALID_PATH, sprintf('invalid table name "%s"', $table));
            }
        }
        sort($tables);

        $backupDir = rtrim($privateBackupsDir, '/\\') . DIRECTORY_SEPARATOR . $backupId;
        $filesDir = $backupDir . DIRECTORY_SEPARATOR . 'files';
        $dbDir = $backupDir . DIRECTORY_SEPARATOR . 'db';

        foreach ([$backupDir, $filesDir, $dbDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to create directory "%s"', $dir));
            }
        }

        $manifest = new BackupManifest(
            backupId: $backupId,
            fromVersion: $fromVersion,
            createdAt: $now,
            completed: $cleanFiles === [] && $tables === [],
            files: [],
            tables: [],
            pendingFiles: $cleanFiles,
            pendingTables: $tables,
            manifestChecksum: $this->computeManifestChecksum([], []),
        );

        $this->writeManifest($backupDir, $manifest);

        return $manifest;
    }

    /**
     * Advance a resumable backup by at most $maxFilesPerStep files and $maxTablesPerStep tables.
     *
     * @throws BackupException
     */
    public function stepBackup(
        string $backupDir,
        string $appRoot,
        BackupDatabaseAdapter $db,
        int $maxFilesPerStep = 25,
        int $maxTablesPerStep = 5,
    ): BackupManifest {
        $manifest = $this->readManifest($backupDir);
        if ($manifest->completed) {
            return $manifest;
        }

        $realAppRoot = realpath($appRoot);
        if ($realAppRoot === false || !is_dir($realAppRoot)) {
            throw BackupException::because(BackupException::REASON_IO_ERROR, 'application root directory does not exist');
        }
        $normalizedRoot = rtrim(str_replace('\\', '/', $realAppRoot), '/') . '/';

        $files = $manifest->files;
        $tables = $manifest->tables;
        $pendingFiles = $manifest->pendingFiles;
        $pendingTables = $manifest->pendingTables;

        $fileBatch = array_splice($pendingFiles, 0, max(1, $maxFilesPerStep));
        foreach ($fileBatch as $rel) {
            $safeRel = $this->validateRelativePath($rel);
            $source = $realAppRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRel);
            if (!is_file($source)) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('source file "%s" not found', $safeRel));
            }

            $realSource = realpath($source);
            $normalizedSource = $realSource === false ? '' : str_replace('\\', '/', $realSource);
            if ($realSource === false || !str_starts_with($normalizedSource, $normalizedRoot)) {
                throw BackupException::because(BackupException::REASON_INVALID_PATH, sprintf('source file "%s" escapes app root', $safeRel));
            }

            $contents = file_get_contents($realSource);
            if (!is_string($contents)) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to read "%s"', $safeRel));
            }

            $dest = $backupDir . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRel);
            $destParent = dirname($dest);
            if (!is_dir($destParent) && !mkdir($destParent, 0700, true) && !is_dir($destParent)) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to create backup parent for "%s"', $safeRel));
            }

            if (file_put_contents($dest, $contents, LOCK_EX) === false) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to write backup file "%s"', $safeRel));
            }

            $files[$safeRel] = hash('sha256', $contents);
        }

        $tableBatch = array_splice($pendingTables, 0, max(1, $maxTablesPerStep));
        foreach ($tableBatch as $table) {
            $dump = $db->dumpTable($table);
            $encoded = json_encode($dump, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $dest = $backupDir . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . $table . '.json';
            if (file_put_contents($dest, $encoded, LOCK_EX) === false) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to write DB snapshot for "%s"', $table));
            }

            $tables[$table] = hash('sha256', $encoded);
        }

        ksort($files);
        ksort($tables);
        $completed = $pendingFiles === [] && $pendingTables === [];

        $updated = new BackupManifest(
            backupId: $manifest->backupId,
            fromVersion: $manifest->fromVersion,
            createdAt: $manifest->createdAt,
            completed: $completed,
            files: $files,
            tables: $tables,
            pendingFiles: $pendingFiles,
            pendingTables: $pendingTables,
            manifestChecksum: $this->computeManifestChecksum($files, $tables),
        );

        $this->writeManifest($backupDir, $updated);

        if ($completed) {
            $this->audit?->record('updater.backup.completed', null, 'backup', $updated->backupId, 'success', [
                'files' => count($files),
                'tables' => count($tables),
            ]);
        }

        return $updated;
    }

    /**
     * Verify backup completeness, manifest checksum, and every file and DB snapshot SHA-256.
     *
     * @throws BackupException
     */
    public function verifyBackup(string $backupDir): BackupManifest
    {
        $manifest = $this->readManifest($backupDir);

        if (!$manifest->completed || $manifest->pendingFiles !== [] || $manifest->pendingTables !== []) {
            throw BackupException::because(BackupException::REASON_INCOMPLETE_BACKUP, 'backup is incomplete');
        }

        $expectedManifestHash = $this->computeManifestChecksum($manifest->files, $manifest->tables);
        if (!hash_equals($expectedManifestHash, $manifest->manifestChecksum)) {
            throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, 'manifest checksum mismatch');
        }

        foreach ($manifest->files as $rel => $expectedHash) {
            $safeRel = $this->validateRelativePath($rel);
            $path = $backupDir . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRel);
            if (!is_file($path)) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('missing backup file "%s"', $safeRel));
            }
            $actual = hash_file('sha256', $path);
            if ($actual === false || !hash_equals($expectedHash, $actual)) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('checksum mismatch for backup file "%s"', $safeRel));
            }
        }

        foreach ($manifest->tables as $table => $expectedHash) {
            $path = $backupDir . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . $table . '.json';
            if (!is_file($path)) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('missing DB snapshot "%s"', $table));
            }
            $actual = hash_file('sha256', $path);
            if ($actual === false || !hash_equals($expectedHash, $actual)) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('checksum mismatch for DB snapshot "%s"', $table));
            }
        }

        return $manifest;
    }

    /**
     * Verify and restore a backup's files and database tables back to $appRoot and $db.
     *
     * @throws BackupException
     */
    public function restoreBackup(
        string $backupDir,
        string $appRoot,
        BackupDatabaseAdapter $db,
    ): BackupManifest {
        $manifest = $this->verifyBackup($backupDir);

        $realAppRoot = realpath($appRoot);
        if ($realAppRoot === false || !is_dir($realAppRoot)) {
            throw BackupException::because(BackupException::REASON_IO_ERROR, 'application root directory does not exist');
        }

        foreach (array_keys($manifest->files) as $rel) {
            $safeRel = $this->validateRelativePath($rel);
            $backupFile = $backupDir . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRel);
            $targetFile = $realAppRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRel);
            $targetParent = dirname($targetFile);
            if (!is_dir($targetParent) && !mkdir($targetParent, 0755, true) && !is_dir($targetParent)) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to create target directory for "%s"', $safeRel));
            }

            $contents = file_get_contents($backupFile);
            if (!is_string($contents) || file_put_contents($targetFile, $contents, LOCK_EX) === false) {
                throw BackupException::because(BackupException::REASON_IO_ERROR, sprintf('unable to restore file "%s"', $safeRel));
            }
        }

        foreach (array_keys($manifest->tables) as $table) {
            $snapshotPath = $backupDir . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . $table . '.json';
            $raw = file_get_contents($snapshotPath);
            if (!is_string($raw)) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('unable to read DB snapshot "%s"', $table));
            }

            try {
                $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('invalid JSON in DB snapshot "%s"', $table));
            }

            if (!is_array($decoded) || !is_string($decoded['schema'] ?? null) || !is_array($decoded['rows'] ?? null)) {
                throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, sprintf('invalid DB snapshot structure for "%s"', $table));
            }

            /** @var list<array<string, mixed>> $rows */
            $rows = array_values(array_filter($decoded['rows'], 'is_array'));
            $db->restoreTable($table, $decoded['schema'], $rows);
        }

        $this->audit?->record('updater.backup.restored', null, 'backup', $manifest->backupId, 'success', [
            'files' => count($manifest->files),
            'tables' => count($manifest->tables),
        ]);

        return $manifest;
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $tables
     */
    private function computeManifestChecksum(array $files, array $tables): string
    {
        ksort($files);
        ksort($tables);

        return hash('sha256', json_encode(['files' => $files, 'tables' => $tables], JSON_THROW_ON_ERROR));
    }

    private function writeManifest(string $backupDir, BackupManifest $manifest): void
    {
        $path = $backupDir . DIRECTORY_SEPARATOR . 'manifest.json';
        $json = json_encode($manifest->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($path, $json, LOCK_EX) === false) {
            throw BackupException::because(BackupException::REASON_IO_ERROR, 'unable to write backup manifest.json');
        }
        @chmod($path, 0600);
    }

    private function readManifest(string $backupDir): BackupManifest
    {
        $path = $backupDir . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($path)) {
            throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, 'backup manifest.json not found');
        }

        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, 'unable to read backup manifest.json');
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, 'malformed backup manifest.json');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw BackupException::because(BackupException::REASON_CORRUPT_BACKUP, 'invalid backup manifest root');
        }

        /** @var array<string, mixed> $decoded */
        return BackupManifest::fromArray($decoded);
    }

    private function validateRelativePath(string $rel): string
    {
        if (
            $rel === ''
            || str_contains($rel, '\\')
            || str_starts_with($rel, '/')
            || preg_match('/^[A-Za-z]:/', $rel) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $rel) === 1
        ) {
            throw BackupException::because(BackupException::REASON_INVALID_PATH, sprintf('invalid relative path "%s"', $rel));
        }

        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                throw BackupException::because(BackupException::REASON_INVALID_PATH, sprintf('path traversal in "%s"', $rel));
            }
        }

        return $rel;
    }
}
