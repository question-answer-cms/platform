<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Modules\Installer\BackupDatabaseAdapter;
use QuestionAnswer\Modules\Installer\MaintenanceLock;
use QuestionAnswer\Modules\Installer\MigrationBatchResult;
use QuestionAnswer\Modules\Installer\ResumableUpdateMigrationRunner;
use QuestionAnswer\Modules\Installer\UpdateBackupService;
use QuestionAnswer\Modules\Installer\UpdateJournal;
use QuestionAnswer\Modules\Installer\UpdateJournalState;
use QuestionAnswer\Modules\Installer\UpdateLockException;
use RuntimeException;

/**
 * Positive and fail-closed negative tests for bounded resumable update migrations
 * and automatic backup recovery on migration failure (UPD-005).
 */
final class ResumableMigrationAndRecoveryTest extends TestCase
{
    private string $tempDir;
    private string $appRoot;
    private string $backupsDir;
    private string $lockPath;
    private string $journalPath;
    private string $progressPath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_upd_mig_' . bin2hex(random_bytes(6));
        $this->appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'app_root';
        $this->backupsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($this->appRoot . DIRECTORY_SEPARATOR . 'app', 0700, true);
        mkdir($this->backupsDir, 0700, true);

        $this->lockPath = $this->tempDir . DIRECTORY_SEPARATOR . 'maintenance.lock';
        $this->journalPath = $this->tempDir . DIRECTORY_SEPARATOR . 'update-journal.json';
        $this->progressPath = $this->tempDir . DIRECTORY_SEPARATOR . 'migration-progress.json';
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testMigrationsRunInBoundedResumableBatchesAcrossRequests(): void
    {
        $now = 1_800_000_000;
        $executed = [];
        $migrations = [
            $this->okMigration('2026_12_18_0001_add_col_a', $executed),
            $this->okMigration('2026_12_18_0002_add_col_b', $executed),
            $this->okMigration('2026_12_18_0003_add_col_c', $executed),
            $this->okMigration('2026_12_18_0004_add_col_d', $executed),
        ];

        $tables = ['questions' => ['schema' => 'CREATE TABLE questions (id INT)', 'rows' => [['id' => 1]]]];
        $db = $this->inMemoryDb($tables);

        $lock = new MaintenanceLock($this->lockPath);
        $journal = new UpdateJournal($this->journalPath);
        $token = $lock->acquire('upd-mig-1', $now);
        $journal->begin('upd-mig-1', '0.4.0', '0.5.0', $this->backupsDir . '/none', $now);

        // Request 1: bounded batch of 2
        $runner1 = new ResumableUpdateMigrationRunner(
            $this->noopConnection(),
            $this->passthroughTx(),
            new UpdateBackupService(),
            new MaintenanceLock($this->lockPath),
            new UpdateJournal($this->journalPath),
            $this->progressPath,
        );

        $batch1 = $runner1->runBatch($token, $migrations, $this->appRoot, $db, maxMigrationsPerBatch: 2, now: $now + 1);
        self::assertSame(MigrationBatchResult::STATUS_IN_PROGRESS, $batch1->status);
        self::assertSame(['2026_12_18_0001_add_col_a', '2026_12_18_0002_add_col_b'], $batch1->appliedInBatch);
        self::assertCount(2, $batch1->pending);

        // Request 2 (fresh runner): resumes and completes remaining 2 without re-running batch 1
        $runner2 = new ResumableUpdateMigrationRunner(
            $this->noopConnection(),
            $this->passthroughTx(),
            new UpdateBackupService(),
            new MaintenanceLock($this->lockPath),
            new UpdateJournal($this->journalPath),
            $this->progressPath,
        );

        $batch2 = $runner2->runBatch($token, $migrations, $this->appRoot, $db, maxMigrationsPerBatch: 2, now: $now + 2);
        self::assertSame(MigrationBatchResult::STATUS_COMPLETED, $batch2->status);
        self::assertSame(['2026_12_18_0003_add_col_c', '2026_12_18_0004_add_col_d'], $batch2->appliedInBatch);
        self::assertSame([], $batch2->pending);
        self::assertSame(
            ['2026_12_18_0001_add_col_a', '2026_12_18_0002_add_col_b', '2026_12_18_0003_add_col_c', '2026_12_18_0004_add_col_d'],
            $executed,
        );

        $journalState = (new UpdateJournal($this->journalPath))->load();
        self::assertNotNull($journalState);
        self::assertContains(UpdateJournalState::STEP_RUN_MIGRATIONS, $journalState->completedSteps);
    }

    public function testFailingMigrationRestoresVerifiedBackupMarksJournalAndReportsClearly(): void
    {
        $now = 1_800_000_000;
        $kernelFile = $this->appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Kernel.php';
        file_put_contents($kernelFile, "<?php\n// original v0.4.0\n");
        $origHash = hash_file('sha256', $kernelFile);

        $tables = [
            'questions' => ['schema' => 'CREATE TABLE questions (id INT)', 'rows' => [['id' => 1, 'title' => 'Pre-update']]],
        ];
        $db = $this->inMemoryDb($tables);

        // 1. Create verified pre-update backup
        $backupService = new UpdateBackupService();
        $backupService->beginBackup('bak-upd-2', '0.4.0', $this->appRoot, ['app/Kernel.php'], $db, $this->backupsDir, $now);
        $backupDir = $this->backupsDir . DIRECTORY_SEPARATOR . 'bak-upd-2';
        $backupService->stepBackup($backupDir, $this->appRoot, $db);

        // 2. Simulate new files applied and partial DB mutation before failing migration
        file_put_contents($kernelFile, "<?php\n// broken v0.5.0\n");
        $tables['questions']['rows'] = [['id' => 1, 'title' => 'Partially migrated']];

        $lock = new MaintenanceLock($this->lockPath);
        $journal = new UpdateJournal($this->journalPath);
        $token = $lock->acquire('upd-mig-fail', $now);
        $journal->begin('upd-mig-fail', '0.4.0', '0.5.0', $backupDir, $now);

        $executed = [];
        $migrations = [
            $this->okMigration('2026_12_18_0001_ok', $executed),
            $this->failingMigration('2026_12_18_0002_boom', 'Duplicate key constraint violation'),
        ];

        $runner = new ResumableUpdateMigrationRunner(
            $this->noopConnection(),
            $this->passthroughTx(),
            $backupService,
            $lock,
            $journal,
            $this->progressPath,
        );

        $result = $runner->runBatch($token, $migrations, $this->appRoot, $db, maxMigrationsPerBatch: 5, now: $now + 5);

        self::assertSame(MigrationBatchResult::STATUS_ROLLED_BACK, $result->status);
        self::assertTrue($result->backupRestored);
        self::assertSame('2026_12_18_0002_boom', $result->failedVersion);
        self::assertStringContainsString('2026_12_18_0002_boom', $result->report);
        self::assertStringContainsString('Duplicate key constraint violation', $result->report);
        self::assertStringContainsString('restored', $result->report);

        // Verify file checksum and DB rows were fully restored to pre-update backup
        self::assertSame($origHash, hash_file('sha256', $kernelFile));
        self::assertSame([['id' => 1, 'title' => 'Pre-update']], $tables['questions']['rows']);

        // Verify journal marked rolled_back and maintenance lock released
        $finalJournal = $journal->load();
        self::assertNotNull($finalJournal);
        self::assertSame(UpdateJournalState::STATUS_ROLLED_BACK, $finalJournal->status);
        self::assertFalse($lock->isActive($now + 6));
    }

    public function testFailClosedRefusesMigrationBatchWithInvalidLockToken(): void
    {
        $now = 1_800_000_000;
        $tables = [];
        $db = $this->inMemoryDb($tables);
        $executed = [];

        $runner = new ResumableUpdateMigrationRunner(
            $this->noopConnection(),
            $this->passthroughTx(),
            new UpdateBackupService(),
            new MaintenanceLock($this->lockPath),
            new UpdateJournal($this->journalPath),
            $this->progressPath,
        );

        $this->expectException(UpdateLockException::class);
        $runner->runBatch('bogus-token', [$this->okMigration('2026_12_18_0001_ok', $executed)], $this->appRoot, $db, 2, $now);
    }

    /**
     * @param list<string> $executed
     */
    private function okMigration(string $version, array &$executed): Migration
    {
        return new class ($version, $executed) implements Migration {
            /**
             * @param list<string> $executed
             */
            public function __construct(
                private readonly string $version,
                private array &$executed,
            ) {
            }

            public function version(): string
            {
                return $this->version;
            }

            public function description(): string
            {
                return 'Test migration ' . $this->version;
            }

            public function isReversible(): bool
            {
                return true;
            }

            public function up(Connection $connection): void
            {
                $this->executed[] = $this->version;
            }

            public function down(Connection $connection): void
            {
            }
        };
    }

    private function failingMigration(string $version, string $errorMessage): Migration
    {
        return new class ($version, $errorMessage) implements Migration {
            public function __construct(
                private readonly string $version,
                private readonly string $errorMessage,
            ) {
            }

            public function version(): string
            {
                return $this->version;
            }

            public function description(): string
            {
                return 'Failing migration ' . $this->version;
            }

            public function isReversible(): bool
            {
                return false;
            }

            public function up(Connection $connection): void
            {
                throw new RuntimeException($this->errorMessage);
            }

            public function down(Connection $connection): void
            {
            }
        };
    }

    private function noopConnection(): Connection
    {
        return new class () implements Connection {
            public function fetchOne(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };
    }

    private function passthroughTx(): TransactionManager
    {
        return new class () implements TransactionManager {
            public function run(callable $callback): mixed
            {
                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };
    }

    /**
     * @param array<string, array{schema: string, rows: list<array<string, mixed>>}> $tables
     */
    private function inMemoryDb(array &$tables): BackupDatabaseAdapter
    {
        return new class ($tables) implements BackupDatabaseAdapter {
            /**
             * @param array<string, array{schema: string, rows: list<array<string, mixed>>}> $tables
             */
            public function __construct(private array &$tables)
            {
            }

            public function listTables(): array
            {
                $names = array_keys($this->tables);
                sort($names);

                return $names;
            }

            public function dumpTable(string $table): array
            {
                return $this->tables[$table] ?? ['schema' => '', 'rows' => []];
            }

            public function restoreTable(string $table, string $schema, array $rows): void
            {
                $this->tables[$table] = ['schema' => $schema, 'rows' => $rows];
            }
        };
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
