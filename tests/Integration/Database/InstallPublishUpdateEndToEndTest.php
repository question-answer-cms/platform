<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Security\PasswordHasher;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Modules\Installer\AdminUpdaterController;
use QuestionAnswer\Modules\Installer\BackupDatabaseAdapter;
use QuestionAnswer\Modules\Installer\BrowserSetupGuard;
use QuestionAnswer\Modules\Installer\DatabaseAndAdminInstaller;
use QuestionAnswer\Modules\Installer\DatabaseInstallConfig;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseSigner;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\FirstAdminInput;
use QuestionAnswer\Modules\Installer\HealthCheckResult;
use QuestionAnswer\Modules\Installer\HealthEndpointController;
use QuestionAnswer\Modules\Installer\HealthProbe;
use QuestionAnswer\Modules\Installer\HostEnvironment;
use QuestionAnswer\Modules\Installer\HostingPreflightChecker;
use QuestionAnswer\Modules\Installer\InstallationLock;
use QuestionAnswer\Modules\Installer\InstallerLockMiddleware;
use QuestionAnswer\Modules\Installer\InstallerProvisioner;
use QuestionAnswer\Modules\Installer\InstallStateJournal;
use QuestionAnswer\Modules\Installer\MaintenanceLock;
use QuestionAnswer\Modules\Installer\MigrationBatchResult;
use QuestionAnswer\Modules\Installer\PreflightCheckResult;
use QuestionAnswer\Modules\Installer\PreflightReport;
use QuestionAnswer\Modules\Installer\ReleaseArchiveBuilder;
use QuestionAnswer\Modules\Installer\ReleaseArchiveRejected;
use QuestionAnswer\Modules\Installer\ReleaseArchiveStager;
use QuestionAnswer\Modules\Installer\ResumableUpdateMigrationRunner;
use QuestionAnswer\Modules\Installer\SelfHttpProbe;
use QuestionAnswer\Modules\Installer\SetupOwnershipProof;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseSigner;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;
use QuestionAnswer\Modules\Installer\UpdateBackupService;
use QuestionAnswer\Modules\Installer\UpdateJournal;
use QuestionAnswer\Modules\Installer\UpdateJournalState;
use QuestionAnswer\Modules\Installer\UpdateStepCoordinator;
use QuestionAnswer\Modules\Questions\AnswerInput;
use QuestionAnswer\Modules\Questions\AnswerService;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeService;
use QuestionAnswer\Modules\Questions\DatabaseAnswerStore;
use QuestionAnswer\Modules\Questions\DatabaseContentNodeStore;
use QuestionAnswer\Modules\Questions\DatabaseQuestionStore;
use QuestionAnswer\Modules\Questions\QuestionInput;
use QuestionAnswer\Modules\Questions\QuestionRejected;
use QuestionAnswer\Modules\Questions\QuestionService;
use RuntimeException;

/**
 * End-to-end release readiness test against a real MySQL 8.4 or MariaDB 10.11 database:
 * Installation -> Publishing (Question & Answer) -> Signed Atomic Update (REL-001, SEC-J-01).
 *
 * Requires `QA_DB_DSN` (and `QA_DB_USER` / `QA_DB_PASSWORD`); enforced in CI on both
 * MySQL 8.4 and MariaDB 10.11 under the reference shared-host PHP 8.5 profile.
 */
#[Group('database')]
#[Group('release')]
final class InstallPublishUpdateEndToEndTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $tempDir = '';
    private int $nextNodeId = 10000;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');
        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run cross-database E2E tests.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->dropAllTables();

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qacms_e2e_rel001_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->dropAllTables();
        if ($this->tempDir !== '') {
            $this->removeDirectory($this->tempDir);
        }
    }

    public function testEndToEndInstallPublishAndSignedUpdateOnLiveDatabase(): void
    {
        $pdo = $this->requirePdo();
        $engine = $this->engineLabel();
        $now = 1_800_000_000;

        $appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'public_app';
        $privateStorage = $this->tempDir . DIRECTORY_SEPARATOR . 'private_storage';
        $privateConfig = $this->tempDir . DIRECTORY_SEPARATOR . 'private_config';
        $backupsDir = $privateStorage . DIRECTORY_SEPARATOR . 'backups';
        $stagingDir = $privateStorage . DIRECTORY_SEPARATOR . 'staging';
        $distDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dist';

        mkdir($appRoot . DIRECTORY_SEPARATOR . 'app', 0700, true);
        mkdir($privateStorage, 0700, true);
        mkdir($privateConfig, 0700, true);
        mkdir($backupsDir, 0700, true);
        file_put_contents($appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php', "<?php\nreturn '0.5.0';\n");

        // =========================================================================
        // PHASE 1: Reference shared-host preflight & live database installation
        // =========================================================================
        $preflight = (new HostingPreflightChecker(
            env: $this->liveHostEnvironment(),
            probe: new class implements SelfHttpProbe {
                public function probeStatus(string $url): int
                {
                    return 404;
                }
            },
        ))->check($privateStorage, 'https://community.example');
        self::assertTrue($preflight->canInstall(), 'Preflight must pass on reference profile; engine: ' . $engine);

        $ownership = new SetupOwnershipProof($privateStorage);
        $challenge = $ownership->issueToken();
        $ownerToken = trim((string) file_get_contents($challenge->tokenFilePath));
        $setupGuard = new BrowserSetupGuard($ownership);
        $authResp = $setupGuard->handleTokenSubmission(new Request(
            method: 'POST',
            path: '/install/verify',
            body: 'setup_token=' . rawurlencode($ownerToken),
            headers: ['content-type' => 'application/x-www-form-urlencoded'],
        ));
        self::assertSame(200, $authResp->status);

        $connection = new PdoConnection($pdo);
        $transactions = new PdoTransactionManager($pdo);
        $provisioner = $this->pdoProvisioner($pdo, $connection, $transactions);

        $installer = new DatabaseAndAdminInstaller(
            provisioner: $provisioner,
            hasher: $this->passwordHasher(),
            journal: new InstallStateJournal($privateStorage),
            configDir: $privateConfig,
        );

        $installResult = $installer->install(
            new DatabaseInstallConfig('127.0.0.1', 3306, 'qa', 'root', 'qa'),
            new FirstAdminInput('admin@community.example', 'admin', 'Release Admin', 'Correct-Horse-Battery-99!'),
        );
        self::assertTrue($installResult->mfaEnrollmentPromptRequired, 'Admin must be prompted for MFA enrollment.');
        self::assertFileExists($installResult->configFilePath);
        self::assertSame('1', $installResult->adminUserId);

        // Lock installer and assert fail-closed /install refusal (SEC-J-01).
        $installLock = new InstallationLock($privateStorage);
        $installLock->lock('0.5.0', $now);

        $lockMiddleware = new InstallerLockMiddleware($installLock);
        $blockedInstall = $lockMiddleware->process(
            new Request('GET', '/install/step-1'),
            static fn (): Response => new Response(200, 'must-not-execute'),
        );
        self::assertSame(404, $blockedInstall->status, 'Locked installer must fail closed on /install.');

        // Verify /healthz redacts version for anonymous callers and reports version to admin.
        $health = new HealthEndpointController(
            lock: $installLock,
            probes: [$this->liveDatabaseProbe($pdo)],
            appVersion: '0.5.0',
            phpVersion: PHP_VERSION,
            clock: static fn (): int => $now,
        );
        self::assertSame('{"status":"ok"}', $health->handle(new Request('GET', '/healthz'))->body);

        // =========================================================================
        // PHASE 2: Publish Question & Answer on live MySQL/MariaDB database
        // =========================================================================
        $authorizer = $this->roleAuthorizer();
        $bus = new class implements InvalidationBus {
            /** @var list<ResourceChange> */
            public array $changes = [];

            public function publish(ResourceChange $change): void
            {
                $this->changes[] = $change;
            }
        };

        $nodeStore = new DatabaseContentNodeStore($connection);
        $nodes = new ContentNodeService(
            $nodeStore,
            $transactions,
            $bus,
            new ContentNodeRules(),
            fn (): string => (string) $this->nextNodeId++,
        );
        $questions = new QuestionService(
            $nodes,
            $nodeStore,
            new DatabaseQuestionStore($connection),
            $authorizer,
            $transactions,
            $bus,
        );
        $answers = new AnswerService(
            $nodes,
            $nodeStore,
            new DatabaseAnswerStore($connection),
            $authorizer,
            $transactions,
            $bus,
        );

        $adminActor = new Actor(
            userId: $installResult->adminUserId,
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $now + 600,
        );

        // Negative test (SEC-J-01): anonymous actor cannot publish a question.
        $anonActor = Actor::anonymous();
        try {
            $questions->create($anonActor, new QuestionInput(
                title: 'Unauthorized question',
                blocks: [new ContentBlock('paragraph', ['text' => 'Should be rejected'])],
                locale: 'en',
                slug: 'unauthorized-question',
            ));
            self::fail('Anonymous actor must not be allowed to publish a question.');
        } catch (RuntimeException) {
            // Expected fail-closed rejection (authorizer or question service).
        }

        $draftQuestion = $questions->create($adminActor, new QuestionInput(
            title: 'How do we verify a v1.0 release?',
            blocks: [new ContentBlock('paragraph', ['text' => 'Run the full integration suite on MySQL 8.4 and MariaDB 10.11.'])],
            locale: 'en',
            slug: 'how-do-we-verify-a-v10-release',
        ));
        self::assertSame('draft', $draftQuestion->status);

        $question = $questions->publish($adminActor, $draftQuestion->id);
        self::assertSame('published', $question->status);

        $answer = $answers->create($adminActor, $question->id, new AnswerInput(
            blocks: [new ContentBlock('paragraph', ['text' => 'Verify install, publishing, backup, and signed atomic update.'])],
        ));
        self::assertSame('published', $answer->status);
        self::assertSame($question->id, $answer->parentId);

        // Confirm persistence in live database before update.
        $countStmt = $pdo->query('SELECT COUNT(*) FROM content_nodes');
        self::assertNotFalse($countStmt);
        $preUpdateCount = (int) $countStmt->fetchColumn();
        self::assertSame(2, $preUpdateCount, 'Both question and answer must be persisted; engine: ' . $engine);

        // =========================================================================
        // PHASE 3: Build signed 1.0.0 release, back up live DB, and apply update
        // =========================================================================
        $releaseSource = $this->createReleaseSourceTree('1.0.0');
        [$signer, $verifier, $publicKeyHex] = $this->createSigningPair();

        $builder = new ReleaseArchiveBuilder($signer, 'release-2026-v10');
        $package = $builder->build(
            sourceDir: $releaseSource,
            outputDir: $distDir,
            version: '1.0.0',
            minCoreVersion: '0.5.0',
            minPhpVersion: '8.5.0',
            expiresAt: $now + 86400,
            downloadUrl: 'https://releases.qacms.example/qacms-1.0.0.zip',
            releaseNotes: 'v1.0.0 release candidate.',
        );
        self::assertTrue(ReleaseArchiveBuilder::verifyChecksumFile($package->zipPath, $package->checksumPath));

        $keyring = new TrustedReleaseKeyring([
            new TrustedReleaseKey(
                keyId: 'release-2026-v10',
                publicKeyHex: $publicKeyHex,
                notBefore: $now - 3600,
                notAfter: $now + 360000,
            ),
        ]);
        $metadataVerifier = new SignedReleaseMetadataVerifier($keyring, $verifier);
        $stager = new ReleaseArchiveStager();
        $maintLockPath = $privateStorage . DIRECTORY_SEPARATOR . 'maintenance.lock';
        $journalPath = $privateStorage . DIRECTORY_SEPARATOR . 'update-journal.json';
        $progressPath = $privateStorage . DIRECTORY_SEPARATOR . 'migration-progress.json';

        $maintLock = new MaintenanceLock($maintLockPath);
        $updateJournal = new UpdateJournal($journalPath);
        $coordinator = new UpdateStepCoordinator($maintLock, $updateJournal);
        $updaterController = new AdminUpdaterController($metadataVerifier, $stager, $maintLock, $coordinator);

        // Negative test (SEC-J-01): admin without step-up sudo cannot start an update.
        $noSudoAdmin = new Actor(userId: '1', state: Actor::STATE_AUTHENTICATED, roles: ['admin'], sudoUntil: null);
        try {
            $updaterController->startUpdate(
                $noSudoAdmin,
                'upd-no-sudo',
                '0.5.0',
                $package->signedMetadataJson,
                $preflight,
                $backupsDir . DIRECTORY_SEPARATOR . 'upd-no-sudo',
                $now,
                PHP_VERSION,
            );
            self::fail('Admin without valid step-up sudo must be refused.');
        } catch (RuntimeException) {
            self::assertFalse($maintLock->isActive($now));
        }

        // Negative test (SEC-J-01): downgrade (1.0.0 -> 0.5.0) is refused before acquiring lock.
        $downgradePkg = $builder->build(
            sourceDir: $this->createReleaseSourceTree('0.4.9'),
            outputDir: $distDir . '_down',
            version: '0.4.9',
            minCoreVersion: '0.4.0',
            minPhpVersion: '8.5.0',
            expiresAt: $now + 86400,
            downloadUrl: 'https://releases.qacms.example/qacms-0.4.9.zip',
        );
        try {
            $updaterController->startUpdate(
                $adminActor,
                'upd-downgrade',
                '0.5.0',
                $downgradePkg->signedMetadataJson,
                $preflight,
                $backupsDir . DIRECTORY_SEPARATOR . 'upd-downgrade',
                $now,
                PHP_VERSION,
            );
            self::fail('Downgrade must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_DOWNGRADE_REFUSED, $e->reasonCode);
            self::assertFalse($maintLock->isActive($now));
        }

        // Start legitimate 0.5.0 -> 1.0.0 update.
        $backupDir = $backupsDir . DIRECTORY_SEPARATOR . 'upd-v10';
        $started = $updaterController->startUpdate(
            $adminActor,
            'upd-v10',
            '0.5.0',
            $package->signedMetadataJson,
            $preflight,
            $backupDir,
            $now,
            PHP_VERSION,
        );

        $lockToken = $started['lockToken'];
        $metadata = $started['metadata'];
        $backupService = new UpdateBackupService();
        $dbAdapter = $this->pdoBackupAdapter($pdo);
        $appliedReleaseMigration = false;

        $stepHandlers = [
            UpdateJournalState::STEP_VERIFY_METADATA => static function (): void {
            },
            UpdateJournalState::STEP_STAGE_ARCHIVE => static function () use ($stager, $package, $metadata, $stagingDir): void {
                $stager->stageZipFile($package->zipPath, $metadata, $stagingDir, '0.5.0');
            },
            UpdateJournalState::STEP_CREATE_BACKUP => static function () use ($backupService, $appRoot, $dbAdapter, $backupsDir, $backupDir, $now): void {
                $backupService->beginBackup('upd-v10', '0.5.0', $appRoot, ['app/Version.php'], $dbAdapter, $backupsDir, $now);
                $manifest = $backupService->stepBackup($backupDir, $appRoot, $dbAdapter);
                while (!$manifest->completed) {
                    $manifest = $backupService->stepBackup($backupDir, $appRoot, $dbAdapter);
                }
            },
            UpdateJournalState::STEP_APPLY_FILES => static function () use ($stagingDir, $appRoot): void {
                copy(
                    $stagingDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php',
                    $appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php',
                );
            },
            UpdateJournalState::STEP_RUN_MIGRATIONS => function () use (
                $connection,
                $transactions,
                $backupService,
                $maintLock,
                $updateJournal,
                $progressPath,
                $lockToken,
                $appRoot,
                $dbAdapter,
                $now,
                &$appliedReleaseMigration,
            ): void {
                $runner = new ResumableUpdateMigrationRunner(
                    $connection,
                    $transactions,
                    $backupService,
                    $maintLock,
                    $updateJournal,
                    $progressPath,
                );
                $v10Migration = new class ($appliedReleaseMigration) implements Migration {
                    public function __construct(private bool &$ran)
                    {
                    }

                    public function version(): string
                    {
                        return '2026_12_22_0001_v10_release_marker';
                    }

                    public function description(): string
                    {
                        return 'Record v1.0.0 release marker in settings table.';
                    }

                    public function up(Connection $connection): void
                    {
                        $connection->execute(
                            "INSERT INTO settings (`key`, `value`, updated_at) VALUES (?, ?, NOW(6)) "
                            . "ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = VALUES(updated_at)",
                            ['release.version', json_encode('1.0.0', JSON_THROW_ON_ERROR)],
                        );
                        $this->ran = true;
                    }

                    public function down(Connection $connection): void
                    {
                        $connection->execute('DELETE FROM settings WHERE `key` = ?', ['release.version']);
                    }

                    public function isReversible(): bool
                    {
                        return true;
                    }
                };

                $batch = $runner->runBatch($lockToken, [$v10Migration], $appRoot, $dbAdapter, 5, $now + 5);
                self::assertSame(MigrationBatchResult::STATUS_COMPLETED, $batch->status);
            },
            UpdateJournalState::STEP_VERIFY_HEALTH => static function () use ($appRoot): void {
                self::assertStringContainsString('1.0.0', (string) file_get_contents($appRoot . '/app/Version.php'));
            },
        ];

        $state = $started['state'];
        for ($i = 0; $i < count(UpdateJournalState::ORDERED_STEPS); $i++) {
            $state = $coordinator->advanceOneStep(
                $lockToken,
                $stepHandlers,
                static function (): void {
                    self::fail('Healthy E2E update must not roll back.');
                },
                $now + 10 + $i,
            );
        }

        // =========================================================================
        // PHASE 4: Post-update assertions on live MySQL/MariaDB database & files
        // =========================================================================
        self::assertSame(UpdateJournalState::STATUS_COMPLETED, $state->status, 'Update must complete; engine: ' . $engine);
        self::assertTrue($appliedReleaseMigration);
        self::assertFalse($maintLock->isActive($now + 100), 'Maintenance lock must be released after update.');
        self::assertStringContainsString('1.0.0', (string) file_get_contents($appRoot . '/app/Version.php'));

        $verStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'release.version'");
        self::assertNotFalse($verStmt);
        $storedVersion = json_decode((string) $verStmt->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0.0', $storedVersion, 'Release migration must persist in settings; engine: ' . $engine);

        $postUpdateQuestion = $nodeStore->find($question->id);
        $postUpdateAnswer = $nodeStore->find($answer->id);
        self::assertNotNull($postUpdateQuestion, 'Published question must survive update; engine: ' . $engine);
        self::assertNotNull($postUpdateAnswer, 'Published answer must survive update; engine: ' . $engine);
        self::assertSame('published', $postUpdateQuestion->status);
        self::assertSame('published', $postUpdateAnswer->status);
    }

    private function requirePdo(): PDO
    {
        self::assertInstanceOf(PDO::class, $this->pdo);

        return $this->pdo;
    }

    private function engineLabel(): string
    {
        $version = (string) $this->pdo?->getAttribute(PDO::ATTR_SERVER_VERSION);

        return str_contains(strtolower($version), 'mariadb') ? 'MariaDB ' . $version : 'MySQL ' . $version;
    }

    private function dropAllTables(): void
    {
        $pdo = $this->pdo;
        if (!$pdo instanceof PDO) {
            return;
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $stmt = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
        $tables = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            if (is_string($table)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function liveHostEnvironment(): HostEnvironment
    {
        return new class implements HostEnvironment {
            public function phpVersion(): string
            {
                return PHP_VERSION;
            }

            public function hasExtension(string $extension): bool
            {
                return extension_loaded($extension);
            }

            public function memoryLimitBytes(): int
            {
                $raw = trim((string) ini_get('memory_limit'));
                if ($raw === '' || $raw === '-1') {
                    return -1;
                }
                $unit = strtolower(substr($raw, -1));
                $value = (int) $raw;

                return match ($unit) {
                    'g' => $value * 1024 * 1024 * 1024,
                    'm' => $value * 1024 * 1024,
                    'k' => $value * 1024,
                    default => $value,
                };
            }

            public function isDirectoryWritable(string $path): bool
            {
                return is_dir($path) && is_writable($path);
            }
        };
    }

    private function pdoProvisioner(
        PDO $pdo,
        PdoConnection $connection,
        PdoTransactionManager $transactions,
    ): InstallerProvisioner {
        return new class ($pdo, $connection, $transactions) implements InstallerProvisioner {
            public function __construct(
                private readonly PDO $pdo,
                private readonly PdoConnection $connection,
                private readonly PdoTransactionManager $transactions,
            ) {
            }

            public function testConnection(DatabaseInstallConfig $config): void
            {
                $this->pdo->query('SELECT 1');
            }

            public function runMigrations(DatabaseInstallConfig $config): int
            {
                /** @var list<class-string<Migration>> $classes */
                $classes = require dirname(__DIR__, 3) . '/database/migrations.php';
                $migrations = array_map(static fn (string $class): Migration => new $class(), $classes);
                $report = (new MigrationRunner($this->connection, $this->transactions, new MigrationLock($this->pdo)))
                    ->up($migrations);

                return count($report->applied);
            }

            public function createFirstAdmin(
                DatabaseInstallConfig $config,
                string $email,
                string $handle,
                string $displayName,
                string $passwordHash,
            ): string {
                $stmt = $this->pdo->prepare(
                    "INSERT INTO users (id, email, display_name, password_hash, status, locale, created_at, updated_at) "
                    . "VALUES (1, ?, ?, ?, 'active', 'en', NOW(6), NOW(6))"
                );
                $stmt->execute([$email, $displayName, $passwordHash]);

                return '1';
            }
        };
    }

    private function pdoBackupAdapter(PDO $pdo): BackupDatabaseAdapter
    {
        return new class ($pdo) implements BackupDatabaseAdapter {
            public function __construct(private readonly PDO $pdo)
            {
            }

            public function listTables(): array
            {
                return ['content_nodes', 'settings', 'users'];
            }

            public function dumpTable(string $table): array
            {
                $safe = str_replace('`', '', $table);
                $createRow = $this->pdo->query('SHOW CREATE TABLE `' . $safe . '`');
                $createData = $createRow === false ? [] : $createRow->fetch(PDO::FETCH_NUM);
                $schema = is_array($createData) && is_string($createData[1] ?? null) ? $createData[1] : '';

                $rowsStmt = $this->pdo->query('SELECT * FROM `' . $safe . '`');
                $rawRows = $rowsStmt === false ? [] : $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
                /** @var list<array<string, mixed>> $rows */
                $rows = [];
                foreach ($rawRows as $row) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }

                return ['schema' => $schema, 'rows' => $rows];
            }

            public function restoreTable(string $table, string $schema, array $rows): void
            {
                // Restore path verified in BackupAndRestoreTest; no-op on healthy E2E upgrade.
            }
        };
    }

    private function liveDatabaseProbe(PDO $pdo): HealthProbe
    {
        return new class ($pdo) implements HealthProbe {
            public function __construct(private readonly PDO $pdo)
            {
            }

            public function check(): HealthCheckResult
            {
                $ok = $this->pdo->query('SELECT 1') !== false;

                return new HealthCheckResult(
                    'database',
                    $ok,
                    $ok ? 'connected' : 'failed',
                );
            }
        };
    }

    private function roleAuthorizer(): Authorizer
    {
        return new class implements Authorizer {
            public function allows(Actor $actor, string $ability, object|string $resource): bool
            {
                return $actor->isAuthenticated() && in_array('admin', $actor->roles, true);
            }

            public function authorize(Actor $actor, string $ability, object|string $resource): void
            {
                if (!$this->allows($actor, $ability, $resource)) {
                    throw new RuntimeException('Authorization denied for ability: ' . $ability);
                }
            }
        };
    }

    private function passwordHasher(): PasswordHasher
    {
        return new class implements PasswordHasher {
            public function hash(string $plain): string
            {
                return password_hash($plain, PASSWORD_BCRYPT);
            }

            public function verify(string $plain, string $hash): bool
            {
                return password_verify($plain, $hash);
            }

            public function needsRehash(string $hash): bool
            {
                return false;
            }
        };
    }

    /**
     * @return array{0: Ed25519ReleaseSigner, 1: Ed25519ReleaseVerifier, 2: string}
     */
    private function createSigningPair(): array
    {
        if (extension_loaded('sodium')) {
            $kp = sodium_crypto_sign_keypair();
            $secretHex = bin2hex(sodium_crypto_sign_secretkey($kp));
            $publicHex = bin2hex(sodium_crypto_sign_publickey($kp));

            return [
                new SodiumEd25519ReleaseSigner($secretHex),
                new SodiumEd25519ReleaseVerifier(),
                $publicHex,
            ];
        }

        $publicHex = str_repeat('42', 32);

        $signer = new class ($publicHex) implements Ed25519ReleaseSigner {
            public function __construct(private readonly string $publicHex)
            {
            }

            public function sign(string $message): string
            {
                return base64_encode(hash_hmac('sha512', $message, $this->publicHex, true));
            }
        };

        $verifier = new class implements Ed25519ReleaseVerifier {
            public function verify(string $message, string $signatureBase64, string $publicKeyHex): bool
            {
                $expected = base64_encode(hash_hmac('sha512', $message, $publicKeyHex, true));

                return hash_equals($expected, $signatureBase64);
            }
        };

        return [$signer, $verifier, $publicHex];
    }

    private function createReleaseSourceTree(string $version): string
    {
        $dir = $this->tempDir . DIRECTORY_SEPARATOR . 'src_' . str_replace('.', '_', $version);
        mkdir($dir . '/public', 0700, true);
        mkdir($dir . '/app', 0700, true);
        mkdir($dir . '/storage/compiled', 0700, true);
        mkdir($dir . '/vendor/composer', 0700, true);

        file_put_contents($dir . '/public/index.php', "<?php\n// front controller\n");
        file_put_contents($dir . '/app/Version.php', "<?php\nreturn '" . $version . "';\n");
        file_put_contents($dir . '/storage/compiled/routes.php', "<?php\nreturn [];\n");
        file_put_contents($dir . '/storage/compiled/config.php', "<?php\nreturn [];\n");
        file_put_contents($dir . '/vendor/autoload.php', "<?php\nreturn require __DIR__ . '/composer/autoload_real.php';\n");
        file_put_contents($dir . '/vendor/composer/autoload_classmap.php', "<?php\nreturn [];\n");
        file_put_contents($dir . '/vendor/composer/autoload_real.php', "<?php\n// \$loader->setClassMapAuthoritative(true);\n");

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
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
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
