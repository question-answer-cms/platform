<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Security\PasswordHasher;
use QuestionAnswer\Modules\Installer\BrowserSetupGuard;
use QuestionAnswer\Modules\Installer\DatabaseAndAdminInstaller;
use QuestionAnswer\Modules\Installer\DatabaseInstallConfig;
use QuestionAnswer\Modules\Installer\DeploymentUrlConfig;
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
use QuestionAnswer\Modules\Installer\ReleaseArchiveBuilder;
use QuestionAnswer\Modules\Installer\ReleaseArchiveRejected;
use QuestionAnswer\Modules\Installer\ReleaseArchiveStager;
use QuestionAnswer\Modules\Installer\ReleasePackageRejected;
use QuestionAnswer\Modules\Installer\SelfHttpProbe;
use QuestionAnswer\Modules\Installer\SetupOwnershipProof;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseSigner;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\SubdirectoryRequestNormalizer;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;
use ZipArchive;

/**
 * End-to-end release ZIP packaging, checksum/signature verification, and full
 * installation on a reference shared-hosting profile (INS-006, SEC-J-01).
 */
final class ReleaseZipAndHostingTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qacms_ins006_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testReleaseZipBuildVerifyAndFullInstallOnReferenceHostProfile(): void
    {
        $sourceDir = $this->createReferenceSourceTree();
        $distDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dist';
        $hostDir = $this->tempDir . DIRECTORY_SEPARATOR . 'host';

        [$signer, $verifier, $publicKeyHex] = $this->createSigningPair();
        $now = 1734500000;

        // 1. Build production release ZIP + SHA-256 checksum + Ed25519-signed metadata.
        $builder = new ReleaseArchiveBuilder($signer, 'release-2026-q4');
        $package = $builder->build(
            sourceDir: $sourceDir,
            outputDir: $distDir,
            version: '0.5.0',
            minCoreVersion: '0.4.0',
            minPhpVersion: '8.5.0',
            expiresAt: $now + 86400,
            downloadUrl: 'https://releases.qacms.example/qacms-0.5.0.zip',
            releaseNotes: 'v0.5 browser installer and signed updater.',
        );

        self::assertFileExists($package->zipPath);
        self::assertFileExists($package->checksumPath);
        self::assertFileExists($package->metadataPath);
        self::assertTrue(ReleaseArchiveBuilder::verifyChecksumFile($package->zipPath, $package->checksumPath));

        // 2. Inspect ZIP entries: production artifacts & classmap-authoritative autoloader present;
        //    zero tests, tools, VCS, dev configs, or .env secrets.
        $zipEntries = $this->listZipEntries($package->zipPath);
        self::assertContains('public/index.php', $zipEntries);
        self::assertContains('app/Modules/Installer/InstallationLock.php', $zipEntries);
        self::assertContains('storage/compiled/routes.php', $zipEntries);
        self::assertContains('vendor/autoload.php', $zipEntries);
        self::assertContains('vendor/composer/autoload_classmap.php', $zipEntries);
        self::assertContains('vendor/composer/autoload_real.php', $zipEntries);

        foreach ($zipEntries as $entry) {
            self::assertStringStartsNotWith('tests/', $entry);
            self::assertStringStartsNotWith('tools/', $entry);
            self::assertStringStartsNotWith('docs/', $entry);
            self::assertStringStartsNotWith('specs/', $entry);
            self::assertStringStartsNotWith('.git/', $entry);
            self::assertStringStartsNotWith('.github/', $entry);
            self::assertStringNotContainsString('.env', $entry);
            self::assertStringNotContainsString('phpunit.xml', $entry);
            self::assertStringNotContainsString('phpstan.neon', $entry);
        }

        // 3. Verify signed metadata and stage ZIP safely into the reference shared host.
        $keyring = new TrustedReleaseKeyring([
            new TrustedReleaseKey(
                keyId: 'release-2026-q4',
                publicKeyHex: $publicKeyHex,
                notBefore: $now - 3600,
                notAfter: $now + 360000,
            ),
        ]);
        $metadataVerifier = new SignedReleaseMetadataVerifier($keyring, $verifier);
        $metadata = $metadataVerifier->verify(
            $package->signedMetadataJson,
            $now,
            currentCoreVersion: '0.4.0',
            currentPhpVersion: '8.5.13',
        );

        $stager = new ReleaseArchiveStager();
        $staged = $stager->stageZipFile($package->zipPath, $metadata, $hostDir, currentVersion: '0.4.0');
        self::assertFileExists($staged->stagingDir . '/public/index.php');
        self::assertFileExists($staged->stagingDir . '/storage/compiled/routes.php');
        self::assertDirectoryDoesNotExist($staged->stagingDir . '/tests');
        self::assertDirectoryDoesNotExist($staged->stagingDir . '/tools');

        // 4. Run full browser installer flow on the extracted reference host profile
        //    (PHP 8.5, required extensions, 128M memory, private storage/config/.env returning 404).
        $privateStorage = $staged->stagingDir . '/storage';
        $privateConfig = $staged->stagingDir . '/config';
        $preflight = (new HostingPreflightChecker(
            env: $this->createReferenceHostEnvironment(),
            probe: $this->createPrivatePathBlockingProbe(),
        ))->check($privateStorage, 'https://community.example/qa');

        self::assertTrue($preflight->canInstall());

        // Ownership proof & setup session lock.
        $ownership = new SetupOwnershipProof($privateStorage);
        $challenge = $ownership->issueToken();
        $ownerToken = trim((string) file_get_contents($challenge->tokenFilePath));
        $setupGuard = new BrowserSetupGuard($ownership);
        $authResponse = $setupGuard->handleTokenSubmission(
            new Request(
                method: 'POST',
                path: '/install/verify',
                body: 'setup_token=' . rawurlencode($ownerToken),
                headers: ['content-type' => 'application/x-www-form-urlencoded'],
            ),
        );
        self::assertSame(200, $authResponse->status);

        // Database, migrations, first admin + MFA prompt, app key, and 0600 config write.
        $installer = new DatabaseAndAdminInstaller(
            provisioner: $this->createProvisioner(),
            hasher: $this->createPasswordHasher(),
            journal: new InstallStateJournal($privateStorage),
            configDir: $privateConfig,
        );
        $installResult = $installer->install(
            new DatabaseInstallConfig('127.0.0.1', 3306, 'qacms_prod', 'qacms_user', 'db-pass-placeholder'),
            new FirstAdminInput('admin@community.example', 'admin', 'Site Admin', 'Correct-Horse-Battery-99!'),
        );
        self::assertTrue($installResult->mfaEnrollmentPromptRequired);
        self::assertFileExists($installResult->configFilePath);

        // Lock installer and verify subdirectory + no-rewrite /install returns 404 and /healthz hides versions.
        $lock = new InstallationLock($privateStorage);
        $lock->lock('0.5.0', $now);

        $normalizer = new SubdirectoryRequestNormalizer(
            new DeploymentUrlConfig('https://community.example', '/qa', rewriteEnabled: false),
        );
        $lockMiddleware = new InstallerLockMiddleware($lock);

        $lockedInstallResponse = $normalizer->process(
            new Request('GET', '/qa/index.php/install/step-1'),
            static fn (Request $req): Response => $lockMiddleware->process(
                $req,
                static fn (): Response => new Response(200, 'should-not-run'),
            ),
        );
        self::assertSame(404, $lockedInstallResponse->status);

        $healthController = new HealthEndpointController(
            lock: $lock,
            probes: [$this->createHealthyProbe('database', 'connected')],
            appVersion: '0.5.0',
            phpVersion: '8.5.13',
            clock: static fn (): int => $now,
        );
        $anonHealth = $healthController->handle(new Request('GET', '/healthz'));
        self::assertSame(200, $anonHealth->status);
        self::assertSame('{"status":"ok"}', $anonHealth->body);

        $adminHealth = $healthController->handle(
            (new Request('GET', '/healthz'))->withAttribute(
                'actor',
                new Actor(userId: $installResult->adminUserId, state: Actor::STATE_AUTHENTICATED, roles: ['admin']),
            ),
        );
        self::assertSame(200, $adminHealth->status);
        self::assertStringContainsString('"app":"0.5.0"', $adminHealth->body);
    }

    public function testPackagerFailsClosedWhenAutoloaderIsNotClassmapAuthoritativeOrArtifactsMissing(): void
    {
        [$signer] = $this->createSigningPair();
        $builder = new ReleaseArchiveBuilder($signer, 'release-2026-q4');
        $distDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dist_fail';

        // Case 1: Non-authoritative autoloader is refused.
        $nonAuthSource = $this->createReferenceSourceTree(authoritativeAutoloader: false);
        try {
            $builder->build(
                $nonAuthSource,
                $distDir,
                '0.5.0',
                '0.4.0',
                '8.5.0',
                1734600000,
                'https://releases.qacms.example/qacms-0.5.0.zip',
            );
            self::fail('Non-authoritative autoloader must be rejected.');
        } catch (ReleasePackageRejected $e) {
            self::assertSame(ReleasePackageRejected::REASON_NON_AUTHORITATIVE_AUTOLOADER, $e->reasonCode);
        }

        // Case 2: Missing compiled artifacts is refused.
        $noCompiledSource = $this->createReferenceSourceTree(includeCompiledArtifacts: false);
        try {
            $builder->build(
                $noCompiledSource,
                $distDir,
                '0.5.0',
                '0.4.0',
                '8.5.0',
                1734600000,
                'https://releases.qacms.example/qacms-0.5.0.zip',
            );
            self::fail('Missing compiled artifacts must be rejected.');
        } catch (ReleasePackageRejected $e) {
            self::assertSame(ReleasePackageRejected::REASON_MISSING_REQUIRED_ARTIFACT, $e->reasonCode);
        }
    }

    public function testTamperedReleaseZipFailsChecksumAndStagerVerification(): void
    {
        $sourceDir = $this->createReferenceSourceTree();
        $distDir = $this->tempDir . DIRECTORY_SEPARATOR . 'dist_tamper';
        [$signer, $verifier, $publicKeyHex] = $this->createSigningPair();
        $now = 1734500000;

        $builder = new ReleaseArchiveBuilder($signer, 'release-2026-q4');
        $package = $builder->build(
            $sourceDir,
            $distDir,
            '0.5.0',
            '0.4.0',
            '8.5.0',
            $now + 86400,
            'https://releases.qacms.example/qacms-0.5.0.zip',
        );

        // Tamper with the ZIP bytes after signing.
        file_put_contents($package->zipPath, 'tampered', FILE_APPEND);
        self::assertFalse(ReleaseArchiveBuilder::verifyChecksumFile($package->zipPath, $package->checksumPath));

        $keyring = new TrustedReleaseKeyring([
            new TrustedReleaseKey('release-2026-q4', $publicKeyHex, $now - 60, $now + 86400),
        ]);
        $metadata = (new SignedReleaseMetadataVerifier($keyring, $verifier))->verify($package->signedMetadataJson, $now);

        $this->expectException(ReleaseArchiveRejected::class);
        (new ReleaseArchiveStager())->stageZipFile(
            $package->zipPath,
            $metadata,
            $this->tempDir . DIRECTORY_SEPARATOR . 'stage_tamper',
            currentVersion: '0.4.0',
        );
    }

    private function createReferenceSourceTree(
        bool $authoritativeAutoloader = true,
        bool $includeCompiledArtifacts = true,
    ): string {
        $root = $this->tempDir . DIRECTORY_SEPARATOR . 'src_' . bin2hex(random_bytes(4));
        $dirs = [
            'app/Modules/Installer',
            'config',
            'database/migrations',
            'public/assets',
            'resources/views',
            'storage/compiled',
            'vendor/composer',
            'tests/Unit',
            'tools',
            'docs',
            'specs',
            '.git',
            '.github/workflows',
        ];

        foreach ($dirs as $dir) {
            mkdir($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir), 0750, true);
        }

        // Production files
        file_put_contents($root . '/composer.json', '{"name":"question-answer-cms/platform"}');
        file_put_contents($root . '/public/index.php', "<?php\n// front controller\n");
        file_put_contents($root . '/public/assets/app.css', 'body { margin: 0; }');
        file_put_contents($root . '/app/Modules/Installer/InstallationLock.php', "<?php\n// lock\n");
        file_put_contents($root . '/config/app.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/database/migrations/001_init.sql', 'SELECT 1;');
        file_put_contents($root . '/resources/views/home.php', '<h1>Q&A</h1>');
        file_put_contents($root . '/vendor/autoload.php', "<?php\nrequire __DIR__ . '/composer/autoload_real.php';\n");
        file_put_contents($root . '/vendor/composer/autoload_classmap.php', "<?php\nreturn [];\n");
        file_put_contents(
            $root . '/vendor/composer/autoload_real.php',
            $authoritativeAutoloader
                ? "<?php\n\$loader->setClassMapAuthoritative(true);\n"
                : "<?php\n\$loader->setClassMapAuthoritative(false);\n",
        );

        if ($includeCompiledArtifacts) {
            file_put_contents($root . '/storage/compiled/routes.php', "<?php\nreturn [];\n");
        }

        // Development, test, VCS, and secret files that MUST be excluded from the release ZIP.
        file_put_contents($root . '/tests/Unit/FakeTest.php', "<?php\n// test\n");
        file_put_contents($root . '/tools/validate_backlog.py', '# dev tool');
        file_put_contents($root . '/docs/README.md', '# docs');
        file_put_contents($root . '/specs/tasks.md', '# specs');
        file_put_contents($root . '/.git/config', '[core]');
        file_put_contents($root . '/.github/workflows/ci.yml', 'name: CI');
        file_put_contents($root . '/.env', 'APP_KEY=local-placeholder');
        file_put_contents($root . '/config/.env.local', 'DB_PASS=local-placeholder');
        file_put_contents($root . '/phpunit.xml.dist', '<phpunit/>');
        file_put_contents($root . '/phpstan.neon.dist', 'parameters:');

        return $root;
    }

    /**
     * @return array{0: Ed25519ReleaseSigner, 1: Ed25519ReleaseVerifier, 2: string}
     */
    private function createSigningPair(): array
    {
        if (function_exists('sodium_crypto_sign_keypair')) {
            $keypair = sodium_crypto_sign_keypair();
            $signingKey = sodium_crypto_sign_secretkey($keypair);
            $publicKey = sodium_crypto_sign_publickey($keypair);

            return [
                new SodiumEd25519ReleaseSigner($signingKey),
                new SodiumEd25519ReleaseVerifier(),
                bin2hex($publicKey),
            ];
        }

        // Deterministic fallback when ext-sodium is not enabled in local dev PHP;
        // CI runs with ext-sodium enabled and exercises real Ed25519 above.
        $publicKeyBytes = str_repeat('k', 32);
        $signer = new class ($publicKeyBytes) implements Ed25519ReleaseSigner {
            public function __construct(private readonly string $keyMaterial)
            {
            }

            public function sign(string $payload): string
            {
                return hash_hmac('sha512', $payload, $this->keyMaterial, true);
            }
        };
        $verifier = new class () implements Ed25519ReleaseVerifier {
            public function verify(string $message, string $signature, string $publicKey): bool
            {
                return hash_equals(hash_hmac('sha512', $message, $publicKey, true), $signature);
            }
        };

        return [$signer, $verifier, bin2hex($publicKeyBytes)];
    }

    /**
     * @return list<string>
     */
    private function listZipEntries(string $zipPath): array
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath) === true);

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name)) {
                $entries[] = $name;
            }
        }

        $zip->close();

        return $entries;
    }

    private function createReferenceHostEnvironment(): HostEnvironment
    {
        return new class () implements HostEnvironment {
            public function phpVersion(): string
            {
                return '8.5.13';
            }

            public function hasExtension(string $extension): bool
            {
                return in_array($extension, ['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'zip', 'intl'], true);
            }

            public function memoryLimitBytes(): int
            {
                return 134217728;
            }

            public function isDirectoryWritable(string $path): bool
            {
                return is_dir($path) && is_writable($path);
            }
        };
    }

    private function createPrivatePathBlockingProbe(): SelfHttpProbe
    {
        return new class () implements SelfHttpProbe {
            public function probeStatus(string $url): int
            {
                return 404;
            }
        };
    }

    private function createProvisioner(): InstallerProvisioner
    {
        return new class () implements InstallerProvisioner {
            public function testConnection(DatabaseInstallConfig $config): void
            {
            }

            public function runMigrations(DatabaseInstallConfig $config): int
            {
                return 12;
            }

            public function createFirstAdmin(
                DatabaseInstallConfig $config,
                string $email,
                string $handle,
                string $displayName,
                string $passwordHash,
            ): string {
                return 'admin-001';
            }
        };
    }

    private function createPasswordHasher(): PasswordHasher
    {
        return new class () implements PasswordHasher {
            public function hash(string $plainPassword): string
            {
                return 'argon2id$' . hash('sha256', $plainPassword);
            }

            public function verify(string $plainPassword, string $hash): bool
            {
                return hash_equals($this->hash($plainPassword), $hash);
            }

            public function needsRehash(string $hash): bool
            {
                return false;
            }
        };
    }

    private function createHealthyProbe(string $name, string $detail): HealthProbe
    {
        return new class ($name, $detail) implements HealthProbe {
            public function __construct(
                private readonly string $name,
                private readonly string $detail,
            ) {
            }

            public function check(): HealthCheckResult
            {
                return new HealthCheckResult($this->name, true, $this->detail);
            }
        };
    }

    private function removeDir(string $dir): void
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
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
