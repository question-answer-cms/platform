<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Modules\Installer\AdminUpdaterController;
use QuestionAnswer\Modules\Installer\BackupDatabaseAdapter;
use QuestionAnswer\Modules\Installer\DiskSpaceGuard;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\MaintenanceLock;
use QuestionAnswer\Modules\Installer\MigrationBatchResult;
use QuestionAnswer\Modules\Installer\PreflightCheckResult;
use QuestionAnswer\Modules\Installer\PreflightReport;
use QuestionAnswer\Modules\Installer\ReleaseArchiveEntry;
use QuestionAnswer\Modules\Installer\ReleaseArchiveRejected;
use QuestionAnswer\Modules\Installer\ReleaseArchiveStager;
use QuestionAnswer\Modules\Installer\ReleaseMetadataRejected;
use QuestionAnswer\Modules\Installer\ResumableUpdateMigrationRunner;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;
use QuestionAnswer\Modules\Installer\UpdateBackupService;
use QuestionAnswer\Modules\Installer\UpdateJournal;
use QuestionAnswer\Modules\Installer\UpdateJournalState;
use QuestionAnswer\Modules\Installer\UpdateStepCoordinator;
use RuntimeException;

/**
 * End-to-end updater resilience suite exercising interrupted updates, signing-key rotation,
 * downgrade refusal, and full-disk recovery on the reference shared-hosting profile (UPD-007).
 */
final class InterruptedUpdateAndRotationEndToEndTest extends TestCase
{
    private string $tempDir;
    private string $appRoot;
    private string $privateDir;
    private string $backupsDir;
    private string $stagingDir;
    private string $lockPath;
    private string $journalPath;
    private string $progressPath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_upd_e2e_' . bin2hex(random_bytes(6));
        $this->appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'public_app';
        $this->privateDir = $this->tempDir . DIRECTORY_SEPARATOR . 'private_storage';
        $this->backupsDir = $this->privateDir . DIRECTORY_SEPARATOR . 'backups';
        $this->stagingDir = $this->privateDir . DIRECTORY_SEPARATOR . 'staging';
        $this->lockPath = $this->privateDir . DIRECTORY_SEPARATOR . 'maintenance.lock';
        $this->journalPath = $this->privateDir . DIRECTORY_SEPARATOR . 'update-journal.json';
        $this->progressPath = $this->privateDir . DIRECTORY_SEPARATOR . 'migration-progress.json';

        mkdir($this->appRoot . DIRECTORY_SEPARATOR . 'app', 0700, true);
        mkdir($this->backupsDir, 0700, true);

        file_put_contents($this->appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php', "<?php\nreturn '0.4.0';\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testInterruptedUpdateStopsAfterEachStageResumesAndCompletesCleanly(): void
    {
        $now = 1_800_000_000;
        $pubHex = str_repeat('55', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $pubHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());
        $stager = new ReleaseArchiveStager();
        $backupService = new UpdateBackupService();

        $tables = ['questions' => ['schema' => 'CREATE TABLE questions (id INT)', 'rows' => [['id' => 1, 'v' => '0.4.0']]]];
        $db = $this->inMemoryDb($tables);
        $preflight = new PreflightReport([
            new PreflightCheckResult('php', 'PHP 8.5', PreflightCheckResult::STATUS_PASS, true, '8.5.0'),
        ]);

        $envelope = $this->signedEnvelope('release-2026', $pubHex, '0.5.0', str_repeat('a', 64), 4096, $now + 3600);
        $backupDir = $this->backupsDir . DIRECTORY_SEPARATOR . 'upd-e2e-1';

        $controller = new AdminUpdaterController(
            $verifier,
            $stager,
            new MaintenanceLock($this->lockPath),
            new UpdateStepCoordinator(new MaintenanceLock($this->lockPath), new UpdateJournal($this->journalPath)),
        );

        $started = $controller->startUpdate(
            $this->adminActor($now + 600),
            'upd-e2e-1',
            '0.4.0',
            $envelope,
            $preflight,
            $backupDir,
            $now,
            '8.5.0',
        );

        $lockToken = $started['lockToken'];
        $metadata = $started['metadata'];
        $migrated = [];

        $stepHandlers = [
            UpdateJournalState::STEP_VERIFY_METADATA => static function (): void {
            },
            UpdateJournalState::STEP_STAGE_ARCHIVE => function () use ($stager, $metadata): void {
                $stager->stageEntries(
                    [new ReleaseArchiveEntry('app/Version.php', "<?php\nreturn '0.5.0';\n")],
                    $metadata,
                    $this->stagingDir,
                    '0.4.0',
                );
            },
            UpdateJournalState::STEP_CREATE_BACKUP => function () use ($backupService, $db, $now): void {
                $backupService->beginBackup('upd-e2e-1', '0.4.0', $this->appRoot, ['app/Version.php'], $db, $this->backupsDir, $now);
                $backupService->stepBackup($this->backupsDir . DIRECTORY_SEPARATOR . 'upd-e2e-1', $this->appRoot, $db);
            },
            UpdateJournalState::STEP_APPLY_FILES => function (): void {
                copy(
                    $this->stagingDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php',
                    $this->appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php',
                );
            },
            UpdateJournalState::STEP_RUN_MIGRATIONS => function () use ($backupService, $lockToken, $db, &$migrated, $now): void {
                $runner = new ResumableUpdateMigrationRunner(
                    $this->noopConnection(),
                    $this->passthroughTx(),
                    $backupService,
                    new MaintenanceLock($this->lockPath),
                    new UpdateJournal($this->journalPath),
                    $this->progressPath,
                );
                $res = $runner->runBatch($lockToken, [$this->okMigration('2026_12_18_0001_v050', $migrated)], $this->appRoot, $db, 5, $now + 5);
                self::assertSame(MigrationBatchResult::STATUS_COMPLETED, $res->status);
            },
            UpdateJournalState::STEP_VERIFY_HEALTH => function (): void {
                self::assertStringContainsString('0.5.0', (string) file_get_contents($this->appRoot . '/app/Version.php'));
            },
        ];

        // Resume across 6 fresh process instances (simulated crash/stop after every step)
        $state = $started['state'];
        for ($i = 0; $i < count(UpdateJournalState::ORDERED_STEPS); $i++) {
            $freshCoord = new UpdateStepCoordinator(
                new MaintenanceLock($this->lockPath),
                new UpdateJournal($this->journalPath),
            );
            $state = $freshCoord->advanceOneStep(
                $lockToken,
                $stepHandlers,
                static function (): void {
                    self::fail('Healthy interrupted-and-resumed update must not roll back.');
                },
                $now + 10 + $i,
            );
        }

        self::assertSame(UpdateJournalState::STATUS_COMPLETED, $state->status);
        self::assertSame(['2026_12_18_0001_v050'], $migrated);
        self::assertFalse((new MaintenanceLock($this->lockPath))->isActive($now + 100));
    }

    public function testSigningKeyRotationEndToEndAndOldKeyRejectionAfterGrace(): void
    {
        $now = 1_800_000_000;
        $oldHex = str_repeat('11', 32);
        $newHex = str_repeat('22', 32);

        $keyring = (new TrustedReleaseKeyring([new TrustedReleaseKey('key-2026', $oldHex)]))
            ->rotate(new TrustedReleaseKey('key-2027', $newHex, notBefore: $now), retireKeyId: 'key-2026', graceUntil: $now + 3600);

        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());

        $oldEnv = $this->signedEnvelope('key-2026', $oldHex, '0.5.0', str_repeat('b', 64), 1024, $now + 10000);
        $newEnv = $this->signedEnvelope('key-2027', $newHex, '0.5.1', str_repeat('c', 64), 1024, $now + 10000);

        // During overlap window: both keys accepted
        self::assertSame('0.5.0', $verifier->verify($oldEnv, $now + 100, '0.4.0', '8.5.0')->version);
        self::assertSame('0.5.1', $verifier->verify($newEnv, $now + 100, '0.4.0', '8.5.0')->version);

        // After grace window: new key succeeds, retired key fails closed
        self::assertSame('0.5.1', $verifier->verify($newEnv, $now + 3601, '0.4.0', '8.5.0')->version);

        try {
            $verifier->verify($oldEnv, $now + 3601, '0.4.0', '8.5.0');
            self::fail('Retired signing key after grace period must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_REVOKED_KEY, $e->reasonCode);
        }
    }

    public function testDowngradeAttemptIsRefusedEndToEndWithoutAcquiringLock(): void
    {
        $now = 1_800_000_000;
        $pubHex = str_repeat('66', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $pubHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());
        $lock = new MaintenanceLock($this->lockPath);
        $controller = new AdminUpdaterController(
            $verifier,
            new ReleaseArchiveStager(),
            $lock,
            new UpdateStepCoordinator($lock, new UpdateJournal($this->journalPath)),
        );

        $downgradeEnvelope = $this->signedEnvelope('release-2026', $pubHex, '0.4.9', str_repeat('d', 64), 2048, $now + 3600);

        try {
            $controller->startUpdate(
                $this->adminActor($now + 600),
                'upd-downgrade',
                '0.5.0',
                $downgradeEnvelope,
                new PreflightReport([]),
                $this->backupsDir . '/upd-downgrade',
                $now,
                '8.5.0',
            );
            self::fail('Downgrade from 0.5.0 to 0.4.9 must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_DOWNGRADE_REFUSED, $e->reasonCode);
            self::assertFalse($lock->isActive($now));
        }
    }

    public function testFullDiskMidUpdateTriggersAutomaticRecoveryToPreUpdateState(): void
    {
        $now = 1_800_000_000;
        $versionFile = $this->appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php';
        $originalHash = hash_file('sha256', $versionFile);

        $tables = ['questions' => ['schema' => 'CREATE TABLE questions (id INT)', 'rows' => [['id' => 1, 'v' => '0.4.0']]]];
        $db = $this->inMemoryDb($tables);

        $backupService = new UpdateBackupService();
        $backupService->beginBackup('upd-diskfull', '0.4.0', $this->appRoot, ['app/Version.php'], $db, $this->backupsDir, $now);
        $backupDir = $this->backupsDir . DIRECTORY_SEPARATOR . 'upd-diskfull';
        $backupService->stepBackup($backupDir, $this->appRoot, $db);

        $lock = new MaintenanceLock($this->lockPath);
        $journal = new UpdateJournal($this->journalPath);
        $coordinator = new UpdateStepCoordinator($lock, $journal);
        $started = $coordinator->start('upd-diskfull', '0.4.0', '0.5.0', $backupDir, $now);
        $lockToken = $started['lockToken'];

        // Simulated reference shared host with only 1 MiB free when 20 MiB package needs 60 MiB
        $fullDiskGuard = new DiskSpaceGuard(static fn (): float => 1_048_576.0);

        $handlers = [
            UpdateJournalState::STEP_VERIFY_METADATA => static function (): void {
            },
            UpdateJournalState::STEP_STAGE_ARCHIVE => static function (): void {
            },
            UpdateJournalState::STEP_CREATE_BACKUP => static function (): void {
            },
            UpdateJournalState::STEP_APPLY_FILES => function () use ($fullDiskGuard, $versionFile, &$tables): void {
                // Simulate partial write before hitting ENOSPC
                file_put_contents($versionFile, "<?php\n// truncated partial write\n");
                $tables['questions']['rows'] = [];
                $fullDiskGuard->assertSufficientSpace($this->appRoot, 20_971_520);
            },
        ];

        $onRollback = function (UpdateJournalState $state) use ($backupService, $db): void {
            $backupService->restoreBackup($state->backupDir, $this->appRoot, $db);
        };

        $state = $started['state'];
        for ($i = 0; $i < 4; $i++) {
            $state = $coordinator->advanceOneStep($lockToken, $handlers, $onRollback, $now + $i + 1);
        }

        self::assertSame(UpdateJournalState::STATUS_ROLLED_BACK, $state->status);
        self::assertStringContainsString('Insufficient disk space', (string) $state->error);
        self::assertSame($originalHash, hash_file('sha256', $versionFile));
        self::assertSame([['id' => 1, 'v' => '0.4.0']], $tables['questions']['rows']);
        self::assertFalse($lock->isActive($now + 10));
    }

    private function adminActor(int $sudoUntil): Actor
    {
        return new Actor(userId: 'admin-1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], sudoUntil: $sudoUntil);
    }

    private function signedEnvelope(
        string $keyId,
        string $pubHex,
        string $version,
        string $sha256,
        int $sizeBytes,
        int $expiresAt,
    ): string {
        $payload = json_encode([
            'version' => $version,
            'minCoreVersion' => '0.4.0',
            'minPhpVersion' => '8.5.0',
            'sha256' => $sha256,
            'sizeBytes' => $sizeBytes,
            'expiresAt' => $expiresAt,
            'downloadUrl' => 'https://releases.questionanswer.dev/qa-cms-' . $version . '.zip',
            'releaseNotes' => 'Release ' . $version,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $pubBytes = hex2bin($pubHex);
        self::assertIsString($pubBytes);
        $sig = hash_hmac('sha256', 'a:' . $payload, $pubBytes, true)
            . hash_hmac('sha256', 'b:' . $payload, $pubBytes, true);

        return json_encode(['keyId' => $keyId, 'signature' => bin2hex($sig), 'payload' => $payload], JSON_THROW_ON_ERROR);
    }

    private function deterministicVerifier(): Ed25519ReleaseVerifier
    {
        return new class () implements Ed25519ReleaseVerifier {
            public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool
            {
                if (strlen($signatureBytes) !== 64 || strlen($publicKeyBytes) !== 32) {
                    return false;
                }

                $expected = hash_hmac('sha256', 'a:' . $message, $publicKeyBytes, true)
                    . hash_hmac('sha256', 'b:' . $message, $publicKeyBytes, true);

                return hash_equals($expected, $signatureBytes);
            }
        };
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
            public function __construct(private readonly string $version, private array &$executed)
            {
            }

            public function version(): string
            {
                return $this->version;
            }

            public function description(): string
            {
                return 'E2E migration';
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
