<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Installer\BackupDatabaseAdapter;
use QuestionAnswer\Modules\Installer\BackupException;
use QuestionAnswer\Modules\Installer\RestoreCommand;
use QuestionAnswer\Modules\Installer\UpdateBackupService;

/**
 * Positive and fail-closed negative tests for resumable pre-update backup and restore (UPD-003).
 */
final class BackupAndRestoreTest extends TestCase
{
    private string $tempDir;
    private string $appRoot;
    private string $backupsDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_upd_bak_' . bin2hex(random_bytes(6));
        $this->appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'app_root';
        $this->backupsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'private_storage' . DIRECTORY_SEPARATOR . 'backups';
        mkdir($this->appRoot . DIRECTORY_SEPARATOR . 'app', 0700, true);
        mkdir($this->appRoot . DIRECTORY_SEPARATOR . 'public', 0700, true);
        mkdir($this->backupsDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testResumableBackupAndRestorePreservesFileAndDatabaseChecksums(): void
    {
        $fileA = $this->appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Kernel.php';
        $fileB = $this->appRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php';
        file_put_contents($fileA, "<?php\n// original v0.4.0 kernel\n");
        file_put_contents($fileB, "<?php\n// original v0.4.0 front controller\n");

        $origHashA = hash_file('sha256', $fileA);
        $origHashB = hash_file('sha256', $fileB);

        $tables = [
            'questions' => ['schema' => 'CREATE TABLE questions (id INT)', 'rows' => [['id' => 1, 'title' => 'Before']]],
            'users' => ['schema' => 'CREATE TABLE users (id INT)', 'rows' => [['id' => 1, 'email' => 'a@example.com']]],
        ];
        $db = $this->inMemoryDb($tables);

        $service = new UpdateBackupService();
        $initial = $service->beginBackup(
            backupId: 'pre-0.5.0',
            fromVersion: '0.4.0',
            appRoot: $this->appRoot,
            relativeFilesToBackup: ['app/Kernel.php', 'public/index.php'],
            db: $db,
            privateBackupsDir: $this->backupsDir,
            now: 1_800_000_000,
        );

        self::assertFalse($initial->completed);
        self::assertCount(2, $initial->pendingFiles);
        self::assertCount(2, $initial->pendingTables);

        $backupDir = $this->backupsDir . DIRECTORY_SEPARATOR . 'pre-0.5.0';

        // Bounded step 1: 1 file + 1 table
        $step1 = $service->stepBackup($backupDir, $this->appRoot, $db, maxFilesPerStep: 1, maxTablesPerStep: 1);
        self::assertFalse($step1->completed);
        self::assertCount(1, $step1->files);
        self::assertCount(1, $step1->tables);

        // Bounded step 2: remaining 1 file + 1 table -> completed
        $step2 = $service->stepBackup($backupDir, $this->appRoot, $db, maxFilesPerStep: 1, maxTablesPerStep: 1);
        self::assertTrue($step2->completed);
        self::assertSame([], $step2->pendingFiles);
        self::assertSame([], $step2->pendingTables);

        // Simulate failed update mutating files and DB rows
        file_put_contents($fileA, "<?php\n// broken v0.5.0 kernel\n");
        file_put_contents($fileB, "<?php\n// broken v0.5.0 index\n");
        $tables['questions']['rows'] = [['id' => 1, 'title' => 'Corrupted']];
        $tables['users']['rows'] = [];

        // Restore via RestoreCommand and verify exact checksums
        $command = new RestoreCommand($service);
        $result = $command->run($backupDir, $this->appRoot, $db);

        self::assertSame(0, $result['exitCode']);
        self::assertSame(2, $result['restoredFiles']);
        self::assertSame(2, $result['restoredTables']);
        self::assertSame($origHashA, hash_file('sha256', $fileA));
        self::assertSame($origHashB, hash_file('sha256', $fileB));
        self::assertSame([['id' => 1, 'title' => 'Before']], $tables['questions']['rows']);
        self::assertSame([['id' => 1, 'email' => 'a@example.com']], $tables['users']['rows']);
    }

    public function testFailClosedRefusesCorruptOrIncompleteBackupOnRestore(): void
    {
        $fileA = $this->appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Kernel.php';
        file_put_contents($fileA, "<?php\n// original\n");
        $tables = ['questions' => ['schema' => 'CREATE TABLE questions (id INT)', 'rows' => [['id' => 1]]]];
        $db = $this->inMemoryDb($tables);
        $service = new UpdateBackupService();

        // 1. Incomplete backup refused
        $service->beginBackup('incomplete-1', '0.4.0', $this->appRoot, ['app/Kernel.php'], $db, $this->backupsDir, 1_800_000_000);
        $incompleteDir = $this->backupsDir . DIRECTORY_SEPARATOR . 'incomplete-1';
        try {
            $service->restoreBackup($incompleteDir, $this->appRoot, $db);
            self::fail('Incomplete backup must be refused.');
        } catch (BackupException $e) {
            self::assertSame(BackupException::REASON_INCOMPLETE_BACKUP, $e->reasonCode);
        }

        // 2. Complete backup, then tamper with backed-up file -> refused by RestoreCommand
        $service->stepBackup($incompleteDir, $this->appRoot, $db);
        file_put_contents($incompleteDir . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Kernel.php', 'TAMPERED');
        file_put_contents($fileA, 'live-untouched');

        $cmdResult = (new RestoreCommand($service))->run($incompleteDir, $this->appRoot, $db);
        self::assertSame(1, $cmdResult['exitCode']);
        self::assertSame('live-untouched', file_get_contents($fileA));
    }

    public function testFailClosedRefusesPathTraversalInBackupFileList(): void
    {
        $tables = [];
        $db = $this->inMemoryDb($tables);
        $service = new UpdateBackupService();

        try {
            $service->beginBackup('bad-path', '0.4.0', $this->appRoot, ['../outside.env'], $db, $this->backupsDir, 1_800_000_000);
            self::fail('Traversal path must be refused.');
        } catch (BackupException $e) {
            self::assertSame(BackupException::REASON_INVALID_PATH, $e->reasonCode);
        }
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
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }

        rmdir($dir);
    }
}
