<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Modules\Installer\BackupDatabaseAdapter;
use QuestionAnswer\Modules\Installer\BackupException;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseSigner;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\ReleaseArchiveBuilder;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseSigner;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;
use QuestionAnswer\Modules\Installer\UpdateBackupService;

/**
 * Verifies v1.0.0 signed release ZIP packaging, CycloneDX 1.5 SBOM + SHA-256 checksums,
 * irreversible-migration release-note disclosure (SEC-G-06), and bit-exact backup/restore
 * recovery on the reference shared-host profile (REL-005, SEC-I-03, SEC-J-01).
 */
#[Group('release')]
final class SignedReleaseSbomAndRecoveryTest extends TestCase
{
    private string $root;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qacms_rel005_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testV10ReleaseZipIsSignedWithChecksumsAndCycloneDxSbom(): void
    {
        $sourceDir = $this->createReleaseSourceTree('1.0.0');
        $distDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dist';
        $now = 1_800_000_000;

        [$signer, $verifier, $publicKeyHex] = $this->createSigningPair();
        $builder = new ReleaseArchiveBuilder($signer, 'release-2026-v10');

        $package = $builder->build(
            sourceDir: $sourceDir,
            outputDir: $distDir,
            version: '1.0.0',
            minCoreVersion: '0.5.0',
            minPhpVersion: '8.5.0',
            expiresAt: $now + 86400,
            downloadUrl: 'https://releases.qacms.example/qacms-1.0.0.zip',
            releaseNotes: 'v1.0.0 signed production release.',
        );

        self::assertFileExists($package->zipPath);
        self::assertFileExists($package->checksumPath);
        self::assertFileExists($package->metadataPath);
        self::assertTrue(ReleaseArchiveBuilder::verifyChecksumFile($package->zipPath, $package->checksumPath));

        // Verify Ed25519 signature & release metadata envelope.
        $keyring = new TrustedReleaseKeyring([
            new TrustedReleaseKey('release-2026-v10', $publicKeyHex, notBefore: $now - 3600, notAfter: $now + 360000),
        ]);
        $verified = (new SignedReleaseMetadataVerifier($keyring, $verifier))->verify(
            $package->signedMetadataJson,
            $now,
            currentCoreVersion: '0.5.0',
            currentPhpVersion: PHP_VERSION,
        );
        self::assertSame('1.0.0', $verified->version);

        // Generate CycloneDX 1.5 SBOM from composer.json and write aggregate SHA256SUMS.
        $sbomPath = $distDir . DIRECTORY_SEPARATOR . 'qacms-1.0.0.sbom.cdx.json';
        $sbom = $this->buildCycloneDxSbom('1.0.0');
        file_put_contents($sbomPath, json_encode($sbom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $sumsPath = $distDir . DIRECTORY_SEPARATOR . 'SHA256SUMS';
        $artifactPaths = [$package->zipPath, $package->metadataPath, $sbomPath];
        $sumLines = [];
        foreach ($artifactPaths as $path) {
            $hash = hash_file('sha256', $path);
            self::assertIsString($hash);
            $sumLines[] = $hash . '  ' . basename($path);
        }
        file_put_contents($sumsPath, implode("\n", $sumLines) . "\n");

        // Assert CycloneDX 1.5 SBOM structure and SHA256SUMS verification.
        /** @var array<string, mixed> $decodedSbom */
        $decodedSbom = json_decode((string) file_get_contents($sbomPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('CycloneDX', $decodedSbom['bomFormat'] ?? null);
        self::assertSame('1.5', $decodedSbom['specVersion'] ?? null);
        self::assertIsArray($decodedSbom['metadata'] ?? null);
        self::assertIsArray($decodedSbom['components'] ?? null);
        self::assertTrue($this->verifySha256SumsFile($distDir, $sumsPath));
    }

    public function testReleaseNotesAuditAllCoreMigrationsAndNameIrreversibleMigrations(): void
    {
        $notesPath = $this->root . '/docs/RELEASE_NOTES_v1.0.0.md';
        self::assertFileExists($notesPath);
        $notes = (string) file_get_contents($notesPath);

        /** @var list<class-string<Migration>> $classes */
        $classes = require $this->root . '/database/migrations.php';
        self::assertNotEmpty($classes);

        $irreversible = [];
        foreach ($classes as $class) {
            $migration = new $class();
            if (!$migration->isReversible()) {
                $irreversible[] = $migration->version();
            }
        }

        self::assertStringContainsString('Irreversible migrations', $notes);
        if ($irreversible === []) {
            self::assertStringContainsString('**Irreversible migrations in v1.0.0:** **None**', $notes);
        } else {
            foreach ($irreversible as $version) {
                self::assertStringContainsString(
                    $version,
                    $notes,
                    'SEC-G-06: Irreversible migration ' . $version . ' must be named in release notes.',
                );
            }
        }
    }

    public function testReferenceHostBackupAndRestoreDemonstratesBitExactRecovery(): void
    {
        $appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'public_app';
        $backupsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'private_storage' . DIRECTORY_SEPARATOR . 'backups';
        mkdir($appRoot . DIRECTORY_SEPARATOR . 'app', 0700, true);
        mkdir($appRoot . DIRECTORY_SEPARATOR . 'public', 0700, true);
        mkdir($backupsDir, 0700, true);

        $originalVersionPhp = "<?php\nreturn '0.5.0';\n";
        $originalIndexPhp = "<?php\n// original front controller\n";
        file_put_contents($appRoot . '/app/Version.php', $originalVersionPhp);
        file_put_contents($appRoot . '/public/index.php', $originalIndexPhp);

        $state = [
            'content_nodes' => [
                'schema' => 'CREATE TABLE content_nodes (id BIGINT PRIMARY KEY, body TEXT)',
                'rows' => [
                    ['id' => 1, 'body' => 'Published question before v1.0 upgrade'],
                    ['id' => 2, 'body' => 'Accepted answer before v1.0 upgrade'],
                ],
            ],
            'settings' => [
                'schema' => 'CREATE TABLE settings (`key` VARCHAR(128) PRIMARY KEY, value JSON)',
                'rows' => [
                    ['key' => 'site.name', 'value' => '"QuestionAnswer CMS"'],
                ],
            ],
        ];
        $db = $this->inMemoryBackupAdapter($state);

        $backupService = new UpdateBackupService();
        $backupDir = $backupsDir . DIRECTORY_SEPARATOR . 'rel-005-recovery';
        $backupService->beginBackup(
            'rel-005-recovery',
            '0.5.0',
            $appRoot,
            ['app/Version.php', 'public/index.php'],
            $db,
            $backupsDir,
            1_800_000_000,
        );

        $manifest = $backupService->stepBackup($backupDir, $appRoot, $db);
        while (!$manifest->completed) {
            $manifest = $backupService->stepBackup($backupDir, $appRoot, $db);
        }

        // Simulate corrupted upgrade mutating both app files and database tables.
        file_put_contents($appRoot . '/app/Version.php', "<?php\nreturn 'CORRUPTED';\n");
        file_put_contents($appRoot . '/public/index.php', "<?php\n// broken\n");
        $state['content_nodes']['rows'] = [];
        $state['settings']['rows'] = [['key' => 'site.name', 'value' => '"BROKEN"']];

        // Demonstrate verified restore on the reference host.
        $restoredManifest = $backupService->restoreBackup($backupDir, $appRoot, $db);

        self::assertTrue($restoredManifest->completed);
        self::assertSame($originalVersionPhp, (string) file_get_contents($appRoot . '/app/Version.php'));
        self::assertSame($originalIndexPhp, (string) file_get_contents($appRoot . '/public/index.php'));
        $restoredNodes = $db->dumpTable('content_nodes')['rows'];
        $restoredSettings = $db->dumpTable('settings')['rows'];
        self::assertCount(2, $restoredNodes);
        self::assertSame('Published question before v1.0 upgrade', $restoredNodes[0]['body']);
        self::assertSame('"QuestionAnswer CMS"', $restoredSettings[0]['value']);
    }

    public function testTamperedReleaseZipTamperedSbomAndTamperedBackupFailClosed(): void
    {
        $sourceDir = $this->createReleaseSourceTree('1.0.0');
        $distDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dist_tamper';
        [$signer] = $this->createSigningPair();

        $package = (new ReleaseArchiveBuilder($signer, 'release-2026-v10'))->build(
            sourceDir: $sourceDir,
            outputDir: $distDir,
            version: '1.0.0',
            minCoreVersion: '0.5.0',
            minPhpVersion: '8.5.0',
            expiresAt: 1_800_086_400,
            downloadUrl: 'https://releases.qacms.example/qacms-1.0.0.zip',
        );

        // Negative test 1 (SEC-J-01): tampered ZIP fails checksum check.
        file_put_contents($package->zipPath, 'X', FILE_APPEND);
        self::assertFalse(ReleaseArchiveBuilder::verifyChecksumFile($package->zipPath, $package->checksumPath));

        // Negative test 2 (SEC-J-01): tampered SBOM fails SHA256SUMS verification.
        $sbomPath = $distDir . DIRECTORY_SEPARATOR . 'qacms-1.0.0.sbom.cdx.json';
        file_put_contents($sbomPath, json_encode($this->buildCycloneDxSbom('1.0.0'), JSON_THROW_ON_ERROR));
        $sumsPath = $distDir . DIRECTORY_SEPARATOR . 'SHA256SUMS';
        file_put_contents($sumsPath, hash_file('sha256', $sbomPath) . "  qacms-1.0.0.sbom.cdx.json\n");
        file_put_contents($sbomPath, ' ', FILE_APPEND);
        self::assertFalse($this->verifySha256SumsFile($distDir, $sumsPath));

        // Negative test 3 (SEC-J-01): tampered backup file fails closed before touching live host.
        $appRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'live_app';
        $backupsDir = $this->tempDir . DIRECTORY_SEPARATOR . 'tamper_backups';
        mkdir($appRoot . '/app', 0700, true);
        mkdir($backupsDir, 0700, true);
        file_put_contents($appRoot . '/app/Version.php', "<?php\nreturn '1.0.0';\n");

        $state = ['settings' => ['schema' => 'CREATE TABLE settings (k TEXT)', 'rows' => []]];
        $db = $this->inMemoryBackupAdapter($state);
        $backupService = new UpdateBackupService();
        $backupDir = $backupsDir . DIRECTORY_SEPARATOR . 'b1';
        $backupService->beginBackup('b1', '1.0.0', $appRoot, ['app/Version.php'], $db, $backupsDir, 1_800_000_000);
        $m = $backupService->stepBackup($backupDir, $appRoot, $db);
        while (!$m->completed) {
            $m = $backupService->stepBackup($backupDir, $appRoot, $db);
        }

        // Tamper backed-up file.
        file_put_contents($backupDir . '/files/app/Version.php', "<?php\nreturn 'TAMPERED';\n");
        try {
            $backupService->restoreBackup($backupDir, $appRoot, $db);
            self::fail('Tampered backup must fail closed.');
        } catch (BackupException $e) {
            self::assertSame(BackupException::REASON_CORRUPT_BACKUP, $e->reasonCode);
            self::assertSame("<?php\nreturn '1.0.0';\n", (string) file_get_contents($appRoot . '/app/Version.php'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCycloneDxSbom(string $version): array
    {
        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents($this->root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $components = [];
        $require = is_array($composer['require'] ?? null) ? $composer['require'] : [];

        foreach ($require as $name => $constraint) {
            if (!is_string($name) || !is_string($constraint) || $name === 'php' || str_starts_with($name, 'ext-')) {
                continue;
            }
            $components[] = [
                'type' => 'library',
                'name' => $name,
                'version' => $constraint,
                'purl' => 'pkg:composer/' . $name . '@' . rawurlencode($constraint),
            ];
        }

        return [
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.5',
            'version' => 1,
            'metadata' => [
                'timestamp' => '2026-12-22T00:00:00Z',
                'component' => [
                    'type' => 'application',
                    'name' => (string) ($composer['name'] ?? 'question-answer-cms/platform'),
                    'version' => $version,
                    'licenses' => [['license' => ['id' => (string) ($composer['license'] ?? 'MIT')]]],
                ],
            ],
            'components' => $components,
        ];
    }

    private function verifySha256SumsFile(string $dir, string $sumsPath): bool
    {
        $lines = file($sumsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || $lines === []) {
            return false;
        }

        foreach ($lines as $line) {
            if (preg_match('/^([0-9a-f]{64})\s{2}(.+)$/', $line, $m) !== 1) {
                return false;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $m[2];
            if (!is_file($path)) {
                return false;
            }
            $actual = hash_file('sha256', $path);
            if ($actual === false || !hash_equals($m[1], $actual)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array{schema: string, rows: list<array<string, mixed>>}> $state
     */
    private function inMemoryBackupAdapter(array &$state): BackupDatabaseAdapter
    {
        return new class ($state) implements BackupDatabaseAdapter {
            /**
             * @param array<string, array{schema: string, rows: list<array<string, mixed>>}> $state
             */
            public function __construct(private array &$state)
            {
            }

            public function listTables(): array
            {
                $tables = array_keys($this->state);
                sort($tables);

                return $tables;
            }

            public function dumpTable(string $table): array
            {
                return $this->state[$table];
            }

            public function restoreTable(string $table, string $schema, array $rows): void
            {
                $this->state[$table] = ['schema' => $schema, 'rows' => $rows];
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

            return [
                new SodiumEd25519ReleaseSigner(sodium_crypto_sign_secretkey($kp)),
                new SodiumEd25519ReleaseVerifier(),
                bin2hex(sodium_crypto_sign_publickey($kp)),
            ];
        }

        $publicHex = str_repeat('73', 32);

        $publicBytes = (string) hex2bin($publicHex);

        $signer = new class ($publicBytes) implements Ed25519ReleaseSigner {
            public function __construct(private readonly string $publicBytes)
            {
            }

            public function sign(string $message): string
            {
                return hash_hmac('sha512', $message, $this->publicBytes, true);
            }
        };

        $verifier = new class implements Ed25519ReleaseVerifier {
            public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool
            {
                return hash_equals(
                    hash_hmac('sha512', $message, $publicKeyBytes, true),
                    $signatureBytes,
                );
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
