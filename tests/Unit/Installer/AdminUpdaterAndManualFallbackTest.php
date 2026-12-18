<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Rendering\Escaper;
use QuestionAnswer\Modules\Installer\AdminUpdaterController;
use QuestionAnswer\Modules\Installer\BackupDatabaseAdapter;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\MaintenanceLock;
use QuestionAnswer\Modules\Installer\PreflightCheckResult;
use QuestionAnswer\Modules\Installer\PreflightReport;
use QuestionAnswer\Modules\Installer\ReleaseArchiveRejected;
use QuestionAnswer\Modules\Installer\ReleaseArchiveStager;
use QuestionAnswer\Modules\Installer\RestoreCommand;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;
use QuestionAnswer\Modules\Installer\UpdateBackupService;
use QuestionAnswer\Modules\Installer\UpdateJournal;
use QuestionAnswer\Modules\Installer\UpdateJournalState;
use QuestionAnswer\Modules\Installer\UpdaterAccessDenied;
use QuestionAnswer\Modules\Installer\UpdateStepCoordinator;
use RuntimeException;
use ZipArchive;

/**
 * Positive and fail-closed negative tests for the Admin Updater UI, step-up authorization,
 * manual signed ZIP fallback, and non-UI recovery path (UPD-006).
 */
final class AdminUpdaterAndManualFallbackTest extends TestCase
{
    private string $tempDir;
    private string $pubHex;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_upd_admin_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
        $this->pubHex = str_repeat('44', 32);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testAdminSeesAvailableUpdateEscapedReleaseNotesPreflightAndStartsWithStepUp(): void
    {
        $now = 1_800_000_000;
        $controller = $this->controller();
        $admin = $this->adminActor($now + 300);
        $preflight = new PreflightReport([
            new PreflightCheckResult('php', 'PHP Version', PreflightCheckResult::STATUS_PASS, true, '8.5.0'),
        ]);

        $envelope = $this->signedMetadataEnvelope('0.5.0', str_repeat('a', 64), 2048, $now + 3600, '<script>alert(1)</script> Security fixes');
        $view = $controller->viewStatus($admin, '0.4.0', $envelope, $preflight, $now, '8.5.0');

        self::assertNotNull($view->availableRelease);
        self::assertSame('0.5.0', $view->availableRelease->version);
        self::assertNotEmpty($view->recoverySteps);

        $html = $view->renderHtml($this->escaper())->toString();
        self::assertStringContainsString('0.5.0', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('Preflight: Passed', $html);

        $started = $controller->startUpdate($admin, 'upd-admin-1', '0.4.0', $envelope, $preflight, $this->tempDir . '/bak', $now, '8.5.0');
        self::assertSame('0.5.0', $started['metadata']->version);
        self::assertSame(UpdateJournalState::STATUS_IN_PROGRESS, $started['state']->status);
        self::assertNotSame('', $started['lockToken']);
    }

    public function testManualSignedZipFallbackStagesVerifiedZipAndRefusesTamperedUpload(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ext-zip is not enabled in this PHP runtime.');
        }

        $now = 1_800_000_000;
        $controller = $this->controller();
        $admin = $this->adminActor($now + 300);

        $zipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'manual-0.5.0.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('app/Release.php', "<?php\n\ndeclare(strict_types=1);\nreturn '0.5.0';\n");
        $zip->close();

        $hash = hash_file('sha256', $zipPath);
        $size = filesize($zipPath);
        self::assertIsString($hash);
        self::assertIsInt($size);

        $envelope = $this->signedMetadataEnvelope('0.5.0', $hash, $size, $now + 3600, 'Manual upload release');
        $stagingDir = $this->tempDir . DIRECTORY_SEPARATOR . 'manual_stage';

        $staged = $controller->stageManualUpload($admin, '0.4.0', $envelope, $zipPath, $stagingDir, $now, '8.5.0');
        self::assertSame(['app/Release.php'], $staged->extractedFiles);
        self::assertFileExists($staged->stagingDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Release.php');

        // Tampered ZIP against the same signed metadata fails closed
        $tamperedZip = $this->tempDir . DIRECTORY_SEPARATOR . 'tampered.zip';
        file_put_contents($tamperedZip, str_repeat('Z', $size));

        try {
            $controller->stageManualUpload($admin, '0.4.0', $envelope, $tamperedZip, $this->tempDir . '/bad_stage', $now, '8.5.0');
            self::fail('Tampered manual upload ZIP must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_HASH_MISMATCH, $e->reasonCode);
        }
    }

    public function testDocumentedOfflineRecoveryWorksWithoutAdminUi(): void
    {
        $now = 1_800_000_000;
        $appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'live_app';
        $backupsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'private_backups';
        mkdir($appRoot . DIRECTORY_SEPARATOR . 'app', 0700, true);
        mkdir($backupsDir, 0700, true);

        $file = $appRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Kernel.php';
        file_put_contents($file, "<?php\n// healthy v0.4.0\n");
        $healthyHash = hash_file('sha256', $file);

        $tables = ['settings' => ['schema' => 'CREATE TABLE settings (k VARCHAR(64))', 'rows' => [['k' => 'v0.4.0']]]];
        $db = $this->inMemoryDb($tables);

        $backupService = new UpdateBackupService();
        $backupService->beginBackup('offline-bak', '0.4.0', $appRoot, ['app/Kernel.php'], $db, $backupsDir, $now);
        $backupDir = $backupsDir . DIRECTORY_SEPARATOR . 'offline-bak';
        $backupService->stepBackup($backupDir, $appRoot, $db);

        // Simulate broken app where admin UI cannot boot
        file_put_contents($file, "<?php\n// fatal syntax error\n");
        $tables['settings']['rows'] = [];

        $runbook = AdminUpdaterController::recoveryRunbook();
        self::assertNotEmpty($runbook);

        $restore = (new RestoreCommand($backupService))->run($backupDir, $appRoot, $db);
        self::assertSame(0, $restore['exitCode']);
        self::assertSame($healthyHash, hash_file('sha256', $file));
        self::assertSame([['k' => 'v0.4.0']], $tables['settings']['rows']);
    }

    public function testFailClosedEnforcesAdminRoleStepUpAndPassingPreflight(): void
    {
        $now = 1_800_000_000;
        $controller = $this->controller();
        $passingPreflight = new PreflightReport([]);
        $failingPreflight = new PreflightReport([
            new PreflightCheckResult('private_storage', 'Storage', PreflightCheckResult::STATUS_FAIL, true, 'Publicly readable'),
        ]);
        $envelope = $this->signedMetadataEnvelope('0.5.0', str_repeat('a', 64), 1024, $now + 3600, 'Notes');

        // 1. Anonymous refused
        try {
            $controller->viewStatus(Actor::anonymous(), '0.4.0', $envelope, $passingPreflight, $now, '8.5.0');
            self::fail('Anonymous caller must be refused.');
        } catch (UpdaterAccessDenied $e) {
            self::assertSame(UpdaterAccessDenied::REASON_UNAUTHENTICATED, $e->reasonCode);
        }

        // 2. Non-admin member refused
        $member = new Actor(userId: 'm-1', state: Actor::STATE_AUTHENTICATED, roles: ['member'], sudoUntil: $now + 300);
        try {
            $controller->startUpdate($member, 'u-1', '0.4.0', $envelope, $passingPreflight, $this->tempDir . '/b', $now, '8.5.0');
            self::fail('Non-admin must be refused.');
        } catch (UpdaterAccessDenied $e) {
            self::assertSame(UpdaterAccessDenied::REASON_NOT_ADMIN, $e->reasonCode);
        }

        // 3. Admin without step-up refused on startUpdate and stageManualUpload
        $noSudoAdmin = $this->adminActor($now - 1);
        try {
            $controller->startUpdate($noSudoAdmin, 'u-2', '0.4.0', $envelope, $passingPreflight, $this->tempDir . '/b', $now, '8.5.0');
            self::fail('Admin without valid step-up must be refused.');
        } catch (UpdaterAccessDenied $e) {
            self::assertSame(UpdaterAccessDenied::REASON_STEP_UP_REQUIRED, $e->reasonCode);
        }

        try {
            $controller->stageManualUpload($noSudoAdmin, '0.4.0', $envelope, $this->tempDir . '/x.zip', $this->tempDir . '/s', $now, '8.5.0');
            self::fail('Manual upload without step-up must be refused.');
        } catch (UpdaterAccessDenied $e) {
            self::assertSame(UpdaterAccessDenied::REASON_STEP_UP_REQUIRED, $e->reasonCode);
        }

        // 4. Failing preflight blocks startUpdate even for step-up admin
        $this->expectException(RuntimeException::class);
        $controller->startUpdate($this->adminActor($now + 300), 'u-3', '0.4.0', $envelope, $failingPreflight, $this->tempDir . '/b', $now, '8.5.0');
    }

    private function controller(): AdminUpdaterController
    {
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $this->pubHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());
        $lock = new MaintenanceLock($this->tempDir . DIRECTORY_SEPARATOR . 'maintenance.lock');
        $journal = new UpdateJournal($this->tempDir . DIRECTORY_SEPARATOR . 'update-journal.json');

        return new AdminUpdaterController(
            metadataVerifier: $verifier,
            stager: new ReleaseArchiveStager(),
            lock: $lock,
            coordinator: new UpdateStepCoordinator($lock, $journal),
        );
    }

    private function adminActor(int $sudoUntil): Actor
    {
        return new Actor(
            userId: 'admin-1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $sudoUntil,
        );
    }

    private function signedMetadataEnvelope(
        string $version,
        string $sha256,
        int $sizeBytes,
        int $expiresAt,
        string $notes,
    ): string {
        $payload = json_encode([
            'version' => $version,
            'minCoreVersion' => '0.4.0',
            'minPhpVersion' => '8.5.0',
            'sha256' => $sha256,
            'sizeBytes' => $sizeBytes,
            'expiresAt' => $expiresAt,
            'downloadUrl' => 'https://releases.questionanswer.dev/qa-cms-' . $version . '.zip',
            'releaseNotes' => $notes,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $pubBytes = hex2bin($this->pubHex);
        self::assertIsString($pubBytes);
        $sig = hash_hmac('sha256', 'a:' . $payload, $pubBytes, true)
            . hash_hmac('sha256', 'b:' . $payload, $pubBytes, true);

        return json_encode([
            'keyId' => 'release-2026',
            'signature' => bin2hex($sig),
            'payload' => $payload,
        ], JSON_THROW_ON_ERROR);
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

    private function escaper(): Escaper
    {
        return new class () implements Escaper {
            public function html(string $value): string
            {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            public function attr(string $value): string
            {
                return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            public function url(string $value): string
            {
                return $value;
            }

            public function jsonLd(array $graph): string
            {
                return json_encode($graph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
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
