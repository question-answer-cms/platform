<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use JsonException;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Contracts\Security\AuditLogger;
use Throwable;

/**
 * Runs update migrations in bounded resumable batches across HTTP requests under the update journal,
 * restoring the verified pre-update backup and reporting clearly if any migration fails (UPD-005).
 */
final class ResumableUpdateMigrationRunner
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
        private readonly UpdateBackupService $backups,
        private readonly MaintenanceLock $lock,
        private readonly UpdateJournal $journal,
        private readonly string $progressFilePath,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Execute at most $maxMigrationsPerBatch pending migrations under the active maintenance lock and journal.
     *
     * @param list<Migration> $migrations
     *
     * @throws UpdateLockException When lock token is invalid or no active journal exists.
     */
    public function runBatch(
        string $lockToken,
        array $migrations,
        string $appRoot,
        BackupDatabaseAdapter $db,
        int $maxMigrationsPerBatch,
        int $now,
    ): MigrationBatchResult {
        $this->lock->assertHeldBy($lockToken, $now);
        $state = $this->journal->load();

        if ($state === null || $state->status !== UpdateJournalState::STATUS_IN_PROGRESS) {
            throw UpdateLockException::because(
                UpdateLockException::REASON_CORRUPT_JOURNAL,
                'no in-progress update journal found for migration batch',
            );
        }

        $allApplied = $this->loadAppliedForUpdate($state->updateId);
        $pendingMigrations = [];
        foreach ($migrations as $migration) {
            if (!in_array($migration->version(), $allApplied, true)) {
                $pendingMigrations[] = $migration;
            }
        }

        $state = $this->journal->recordStepStarted($state, UpdateJournalState::STEP_RUN_MIGRATIONS, $now);

        $batch = array_slice($pendingMigrations, 0, max(1, $maxMigrationsPerBatch));
        $appliedInBatch = [];

        foreach ($batch as $migration) {
            try {
                $this->transactions->run(function () use ($migration): void {
                    $migration->up($this->connection);
                });
            } catch (Throwable $e) {
                return $this->recoverFromFailure($state, $lockToken, $migration->version(), $e, $appRoot, $db, $appliedInBatch, $allApplied, $now);
            }

            $allApplied[] = $migration->version();
            $appliedInBatch[] = $migration->version();
            $this->saveAppliedForUpdate($state->updateId, $allApplied);
        }

        $remainingVersions = [];
        foreach ($migrations as $migration) {
            if (!in_array($migration->version(), $allApplied, true)) {
                $remainingVersions[] = $migration->version();
            }
        }

        if ($remainingVersions === []) {
            $this->journal->recordStepCompleted($state, UpdateJournalState::STEP_RUN_MIGRATIONS, $now);
            $this->clearProgress();

            $this->audit?->record('updater.migrations.completed', null, 'update', $state->updateId, 'success', [
                'applied_total' => count($allApplied),
            ]);

            return new MigrationBatchResult(
                status: MigrationBatchResult::STATUS_COMPLETED,
                appliedInBatch: $appliedInBatch,
                allApplied: $allApplied,
                pending: [],
                backupRestored: false,
                failedVersion: null,
                report: sprintf('All %d update migrations completed.', count($allApplied)),
            );
        }

        return new MigrationBatchResult(
            status: MigrationBatchResult::STATUS_IN_PROGRESS,
            appliedInBatch: $appliedInBatch,
            allApplied: $allApplied,
            pending: $remainingVersions,
            backupRestored: false,
            failedVersion: null,
            report: sprintf(
                'Applied %d migration(s) in batch (%d/%d complete; %d remaining).',
                count($appliedInBatch),
                count($allApplied),
                count($migrations),
                count($remainingVersions),
            ),
        );
    }

    /**
     * @param list<string> $appliedInBatch
     * @param list<string> $allApplied
     */
    private function recoverFromFailure(
        UpdateJournalState $state,
        string $lockToken,
        string $failedVersion,
        Throwable $failure,
        string $appRoot,
        BackupDatabaseAdapter $db,
        array $appliedInBatch,
        array $allApplied,
        int $now,
    ): MigrationBatchResult {
        $backupRestored = false;
        $restoreNote = '';

        try {
            $this->backups->restoreBackup($state->backupDir, $appRoot, $db);
            $backupRestored = true;
            $restoreNote = sprintf('Pre-update backup at "%s" was verified and restored.', $state->backupDir);
        } catch (Throwable $restoreError) {
            $restoreNote = sprintf('Automatic backup restore also failed: %s', $restoreError->getMessage());
        }

        $report = sprintf(
            'Migration "%s" failed (%s). %s',
            $failedVersion,
            $failure->getMessage(),
            $restoreNote,
        );

        $this->journal->markRolledBack($state, $report, $now);
        $this->clearProgress();
        $this->lock->release($lockToken);

        $this->audit?->record('updater.migrations.failed', null, 'update', $state->updateId, 'failed', [
            'failed_version' => $failedVersion,
            'backup_restored' => $backupRestored,
        ]);

        return new MigrationBatchResult(
            status: MigrationBatchResult::STATUS_ROLLED_BACK,
            appliedInBatch: $appliedInBatch,
            allApplied: $allApplied,
            pending: [],
            backupRestored: $backupRestored,
            failedVersion: $failedVersion,
            report: $report,
        );
    }

    /**
     * @return list<string>
     */
    private function loadAppliedForUpdate(string $updateId): array
    {
        if (!is_file($this->progressFilePath)) {
            return [];
        }

        $raw = file_get_contents($this->progressFilePath);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded) || ($decoded['updateId'] ?? null) !== $updateId || !is_array($decoded['applied'] ?? null)) {
            return [];
        }

        $versions = [];
        foreach ($decoded['applied'] as $v) {
            if (is_string($v)) {
                $versions[] = $v;
            }
        }

        return $versions;
    }

    /**
     * @param list<string> $applied
     */
    private function saveAppliedForUpdate(string $updateId, array $applied): void
    {
        $dir = dirname($this->progressFilePath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to create migration progress directory');
        }

        $tmp = $this->progressFilePath . '.tmp.' . bin2hex(random_bytes(6));
        $json = json_encode(['updateId' => $updateId, 'applied' => $applied], JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to write migration progress');
        }
        @chmod($tmp, 0600);
        rename($tmp, $this->progressFilePath);
    }

    private function clearProgress(): void
    {
        if (is_file($this->progressFilePath)) {
            @unlink($this->progressFilePath);
        }
    }
}
