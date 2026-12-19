<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Security\PasswordHasher;
use QuestionAnswer\Modules\Installer\DatabaseAndAdminInstaller;
use QuestionAnswer\Modules\Installer\DatabaseInstallConfig;
use QuestionAnswer\Modules\Installer\FirstAdminInput;
use QuestionAnswer\Modules\Installer\HostEnvironment;
use QuestionAnswer\Modules\Installer\HostingPreflightChecker;
use QuestionAnswer\Modules\Installer\InstallationLock;
use QuestionAnswer\Modules\Installer\InstallerProvisioner;
use QuestionAnswer\Modules\Installer\InstallStateJournal;
use QuestionAnswer\Modules\Installer\ReleaseZipBuilder;
use QuestionAnswer\Modules\Installer\ReleaseZipPolicy;
use QuestionAnswer\Modules\Installer\SelfHttpProbe;
use QuestionAnswer\Modules\Installer\SetupOwnershipProof;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;
use RuntimeException;
use ZipArchive;

/**
 * Verifies INS-006: building a production release ZIP with production dependencies,
 * compiled artifacts, and classmap-authoritative autoloader (excluding tests, tools,
 * and dev files), SHA-256 checksum, Ed25519 signature + UPD-001 metadata envelope,
 * and completing a full installation from the extracted ZIP on the reference host profile.
 */
final class ReleaseZipPolicyAndBuilderTest extends TestCase
{
    private const NOW = 1797700000;

    private string $tempRoot = '';

    protected function setUp(): void
    {
        $this->tempRoot = sys_get_temp_dir() . '/qa-ins-006-' . bin2hex(random_bytes(8));
        mkdir($this->tempRoot, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tempRoot);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);

        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $dir . '/' . $entry;

                if (is_dir($path) && !is_link($path)) {
                    $this->removeTree($path);
                } else {
                    @unlink($path);
                }
            }
        }

        @rmdir($dir);
    }

    private function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);

        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        file_put_contents($path, $content);
    }

    private function seedSourceTree(string $sourceDir): void
    {
        // Production runtime files, compiled artifacts, and classmap-authoritative autoloader.
        $this->writeFile($sourceDir . '/composer.json', '{"name":"question-answer-cms/platform","config":{"classmap-authoritative":true}}');
        $this->writeFile($sourceDir . '/app/Core/Bootstrap/Kernel.php', "<?php\n// runtime kernel\n");
        $this->writeFile($sourceDir . '/public/index.php', "<?php\n// front controller\n");
        $this->writeFile($sourceDir . '/resources/views/layouts/app.php', "<!doctype html>\n");
        $this->writeFile($sourceDir . '/config/.gitkeep', '');
        $this->writeFile($sourceDir . '/database/migrations.php', "<?php\nreturn [];\n");
        $this->writeFile($sourceDir . '/storage/compiled/routes.php', "<?php\nreturn [];\n");
        $this->writeFile($sourceDir . '/vendor/autoload.php', "<?php\nreturn true;\n");
        $this->writeFile($sourceDir . '/vendor/composer/autoload_classmap.php', "<?php\nreturn [];\n");

        // Development, test, tool, and secret files that MUST be stripped from the release ZIP.
        $this->writeFile($sourceDir . '/tests/Unit/SampleTest.php', "<?php\n");
        $this->writeFile($sourceDir . '/tools/validate_specs.py', "print('dev')\n");
        $this->writeFile($sourceDir . '/specs/006-v05-installer-and-updater/tasks.md', "# tasks\n");
        $this->writeFile($sourceDir . '/backlog/tasks.json', "[]\n");
        $this->writeFile($sourceDir . '/.github/workflows/ci.yml', "name: CI\n");
        $this->writeFile($sourceDir . '/phpunit.xml.dist', "<phpunit/>\n");
        $this->writeFile($sourceDir . '/phpstan.neon.dist', "parameters:\n");
        $this->writeFile($sourceDir . '/vendor/phpunit/phpunit/phpunit', "dev-bin\n");
        $this->writeFile($sourceDir . '/.env', "APP_ENV=local\n");
        $this->writeFile($sourceDir . '/storage/install.lock', "locked\n");
    }

    public function testBuildsSignedReleaseZipAndInstallsCleanlyOnReferenceHostProfile(): void
    {
        if (!class_exists(ZipArchive::class) || !extension_loaded('sodium')) {
            self::markTestSkipped('ext-zip and ext-sodium are required for release ZIP signing tests.');
        }

        $sourceDir = $this->tempRoot . '/src';
        $distDir = $this->tempRoot . '/dist';
        $hostDir = $this->tempRoot . '/host';
        $this->seedSourceTree($sourceDir);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $builder = new ReleaseZipBuilder();
        $artifact = $builder->build(
            sourceDir: $sourceDir,
            outputDir: $distDir,
            version: '0.5.0',
            keyId: 'rel-2026-q4',
            secretKeyBytes: $secretKey,
            expiresAt: self::NOW + 86400,
        );

        // 1. Verify checksum, detached Ed25519 signature, and UPD-001 signed metadata envelope.
        $builder->verifyArtifact($artifact, $publicKey);

        $envelopeRaw = file_get_contents($artifact->metadataEnvelopePath);
        self::assertIsString($envelopeRaw);
        $keyring = new TrustedReleaseKeyring([
            new TrustedReleaseKey('rel-2026-q4', bin2hex($publicKey)),
        ]);
        $verifiedMeta = (new SignedReleaseMetadataVerifier($keyring))
            ->verify($envelopeRaw, self::NOW, '0.5.0', '8.5.4');
        self::assertSame('0.5.0', $verifiedMeta->version);
        self::assertSame($artifact->sha256, $verifiedMeta->sha256);

        // 2. Audit every entry in the ZIP: production files present, dev/test/tools excluded.
        $zip = new ZipArchive();
        self::assertTrue($zip->open($artifact->zipPath));
        $zipEntries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if (is_string($name)) {
                $zipEntries[] = $name;
            }
        }

        self::assertSame([], ReleaseZipPolicy::auditEntries($zipEntries));
        self::assertContains('storage/compiled/routes.php', $zipEntries);
        self::assertContains('vendor/composer/autoload_classmap.php', $zipEntries);
        self::assertNotContains('tests/Unit/SampleTest.php', $zipEntries);
        self::assertNotContains('tools/validate_specs.py', $zipEntries);
        self::assertNotContains('.env', $zipEntries);

        // 3. Extract ZIP into clean reference host directory and execute full install flow.
        mkdir($hostDir, 0700, true);
        self::assertTrue($zip->extractTo($hostDir));
        $zip->close();

        self::assertFileExists($hostDir . '/storage/compiled/routes.php');
        self::assertFileExists($hostDir . '/vendor/composer/autoload_classmap.php');
        self::assertDirectoryDoesNotExist($hostDir . '/tests');
        self::assertDirectoryDoesNotExist($hostDir . '/tools');

        $hostStorage = $hostDir . '/storage';
        $hostConfig = $hostDir . '/config';

        // Preflight on reference shared-hosting profile (PHP 8.5, 128M, required extensions, isolated private paths).
        $refEnv = new class ($hostStorage) implements HostEnvironment {
            public function __construct(private readonly string $storagePath)
            {
            }

            public function phpVersion(): string
            {
                return '8.5.4';
            }

            public function hasExtension(string $extension): bool
            {
                return in_array($extension, HostingPreflightChecker::REQUIRED_EXTENSIONS, true);
            }

            public function memoryLimitBytes(): int
            {
                return HostingPreflightChecker::MIN_MEMORY_BYTES;
            }

            public function isDirectoryWritable(string $path): bool
            {
                return $path === $this->storagePath && is_writable($path);
            }
        };

        $refProbe = new class () implements SelfHttpProbe {
            public function probeStatus(string $url): int
            {
                return 404;
            }
        };

        $preflight = (new HostingPreflightChecker($refEnv, $refProbe))
            ->check($hostStorage, 'https://ref-host.example');
        self::assertTrue($preflight->canInstall());

        // Ownership proof + DB/admin setup + post-install lock on extracted ZIP tree.
        $proof = new SetupOwnershipProof($hostStorage, static fn (): int => self::NOW);
        $challenge = $proof->issueToken(600);
        $token = trim((string) file_get_contents($challenge->tokenFilePath));
        $session = $proof->verifyAndStartSession($token);
        self::assertNotSame('', $session->sessionId);

        $provisioner = new class () implements InstallerProvisioner {
            public function testConnection(DatabaseInstallConfig $db): void
            {
            }

            public function runMigrations(DatabaseInstallConfig $db): int
            {
                return 10;
            }

            public function createFirstAdmin(
                DatabaseInstallConfig $db,
                string $email,
                string $handle,
                string $displayName,
                string $passwordHash,
            ): string {
                return 'u-ref-admin';
            }
        };

        $hasher = new class () implements PasswordHasher {
            public function hash(string $plainPassword): string
            {
                return 'hash:' . hash('sha256', $plainPassword);
            }

            public function verify(string $plainPassword, string $storedHash): bool
            {
                return hash_equals($storedHash, $this->hash($plainPassword));
            }

            public function needsRehash(string $storedHash): bool
            {
                return false;
            }
        };

        $installer = new DatabaseAndAdminInstaller(
            $provisioner,
            $hasher,
            new InstallStateJournal($hostStorage),
            $hostConfig,
        );

        $installResult = $installer->install(
            new DatabaseInstallConfig('127.0.0.1', 3306, 'qa_ref', 'qa_ref', 'ref-db-pass-0000'),
            new FirstAdminInput('admin@ref-host.example', 'admin', 'Reference Admin', 'Correct-Horse-99!'),
        );

        self::assertSame('u-ref-admin', $installResult->adminUserId);
        self::assertFileExists($hostConfig . '/app.php');

        $lock = new InstallationLock($hostStorage);
        $lock->lock('0.5.0', self::NOW);
        self::assertTrue($lock->isLocked());
    }

    public function testTamperedZipFailsVerificationAndMissingClassmapIsRefused(): void
    {
        if (!class_exists(ZipArchive::class) || !extension_loaded('sodium')) {
            self::markTestSkipped('ext-zip and ext-sodium are required for release ZIP signing tests.');
        }

        $sourceDir = $this->tempRoot . '/src-tamper';
        $distDir = $this->tempRoot . '/dist-tamper';
        $this->seedSourceTree($sourceDir);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $builder = new ReleaseZipBuilder();
        $artifact = $builder->build(
            sourceDir: $sourceDir,
            outputDir: $distDir,
            version: '0.5.1',
            keyId: 'rel-2026-q4',
            secretKeyBytes: $secretKey,
            expiresAt: self::NOW + 86400,
        );

        // Tamper with the ZIP bytes; verification must fail closed.
        file_put_contents($artifact->zipPath, 'tampered', FILE_APPEND);

        try {
            $builder->verifyArtifact($artifact, $publicKey);
            self::fail('Tampered release ZIP must fail verification.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('checksum mismatch', $e->getMessage());
        }

        // Remove classmap-authoritative autoloader; builder must refuse to package.
        unlink($sourceDir . '/vendor/composer/autoload_classmap.php');

        $this->expectException(InvalidArgumentException::class);
        $builder->build(
            sourceDir: $sourceDir,
            outputDir: $distDir,
            version: '0.5.2',
            keyId: 'rel-2026-q4',
            secretKeyBytes: $secretKey,
            expiresAt: self::NOW + 86400,
        );
    }
}
