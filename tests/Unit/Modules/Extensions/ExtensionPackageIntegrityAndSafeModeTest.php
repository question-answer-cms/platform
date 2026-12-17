<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Extensions\Ed25519SignatureVerifier;
use QuestionAnswer\Modules\Extensions\ExtensionPackageInstaller;
use QuestionAnswer\Modules\Extensions\PackageRejected;
use QuestionAnswer\Modules\Extensions\SafeModeBootGuard;
use QuestionAnswer\Modules\Extensions\SodiumEd25519Verifier;
use ZipArchive;

#[CoversClass(ExtensionPackageInstaller::class)]
#[CoversClass(SafeModeBootGuard::class)]
#[CoversClass(SodiumEd25519Verifier::class)]
#[CoversClass(PackageRejected::class)]
final class ExtensionPackageIntegrityAndSafeModeTest extends TestCase
{
    private const NOW = 1_797_000_000;

    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qa-ext-pkg-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }

    private function adminWithSudo(): Actor
    {
        return new Actor('admin-1', Actor::STATE_AUTHENTICATED, ['admin'], null, self::NOW + 300);
    }

    /**
     * @param array<string, string> $files
     */
    private function createZip(string $name, array $files, ?string $symlinkEntry = null): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . $name;
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));

        foreach ($files as $entry => $content) {
            $zip->addFromString($entry, $content);
        }

        if ($symlinkEntry !== null) {
            $zip->addFromString($symlinkEntry, '/etc/passwd');
            $index = $zip->locateName($symlinkEntry);
            if ($index !== false) {
                $zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, (0120777 << 16));
            }
        }

        $zip->close();

        return $path;
    }

    /**
     * @param list<array{action: string, outcome: string}> $events
     */
    private function makeAudit(array &$events): AuditLogger
    {
        return new class ($events) implements AuditLogger {
            /**
             * @param list<array{action: string, outcome: string}> $events
             */
            public function __construct(private array &$events)
            {
            }

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                $this->events[] = ['action' => $action, 'outcome' => $outcome];
            }
        };
    }

    /**
     * Returns [verifier, publicKeyBase64, signFn], using real libsodium Ed25519 when ext-sodium is loaded.
     *
     * @return array{0: Ed25519SignatureVerifier, 1: string, 2: callable(string): string}
     */
    private function makeSignerAndVerifier(): array
    {
        if (function_exists('sodium_crypto_sign_keypair')) {
            $keypair = sodium_crypto_sign_keypair();
            $pub = sodium_crypto_sign_publickey($keypair);
            $sec = sodium_crypto_sign_secretkey($keypair);

            return [
                new SodiumEd25519Verifier(),
                base64_encode($pub),
                static fn (string $msg): string => base64_encode(sodium_crypto_sign_detached($msg, $sec)),
            ];
        }

        $sharedKey = str_repeat('K', 32);
        $verifier = new class () implements Ed25519SignatureVerifier {
            public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool
            {
                return hash_equals(hash_hmac('sha512', $message, $publicKeyBytes, true), $signatureBytes);
            }
        };

        return [
            $verifier,
            base64_encode($sharedKey),
            static fn (string $msg): string => base64_encode(hash_hmac('sha512', $msg, $sharedKey, true)),
        ];
    }

    public function testVerifiesDetachedSignatureAndExtractsSafeArchive(): void
    {
        [$verifier, $pubB64, $sign] = $this->makeSignerAndVerifier();
        $events = [];
        $installer = new ExtensionPackageInstaller(['release-2026' => $pubB64], $this->makeAudit($events), $verifier);

        $archive = $this->createZip('valid.zip', [
            'extension.json' => '{"id":"acme/demo"}',
            'src/Module.php' => '<?php // ok',
        ]);
        $bytes = file_get_contents($archive);
        self::assertIsString($bytes);

        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'out-valid';
        $result = $installer->verifyAndExtract(
            $this->adminWithSudo(),
            $archive,
            $target,
            $sign($bytes),
            'release-2026',
            self::NOW
        );

        self::assertSame('verified', $result['signatureState']);
        self::assertSame('release-2026', $result['keyId']);
        self::assertSame(['extension.json', 'src/Module.php'], $result['entries']);
        self::assertFileExists($target . DIRECTORY_SEPARATOR . 'extension.json');
        self::assertFileExists($target . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Module.php');
    }

    public function testRefusesBadSignatureUntrustedKeyAndUnsignedWithoutOverride(): void
    {
        [$verifier, $pubB64, $sign] = $this->makeSignerAndVerifier();
        $events = [];
        $installer = new ExtensionPackageInstaller(['release-2026' => $pubB64], $this->makeAudit($events), $verifier);
        $archive = $this->createZip('pkg.zip', ['extension.json' => '{"id":"acme/demo"}']);
        $target = $this->tempDir . DIRECTORY_SEPARATOR . 'out-denied';

        // 1. Bad signature refused before extraction.
        try {
            $installer->verifyAndExtract($this->adminWithSudo(), $archive, $target, $sign('different bytes'), 'release-2026', self::NOW);
            self::fail('Expected invalid signature refusal.');
        } catch (PackageRejected $e) {
            self::assertSame(PackageRejected::REASON_INVALID_SIGNATURE, $e->reasonCode);
        }
        self::assertDirectoryDoesNotExist($target);

        // 2. Unknown key ID refused.
        try {
            $installer->verifyAndExtract($this->adminWithSudo(), $archive, $target, $sign('x'), 'unknown-key', self::NOW);
            self::fail('Expected untrusted key refusal.');
        } catch (PackageRejected $e) {
            self::assertSame(PackageRejected::REASON_UNTRUSTED_KEY, $e->reasonCode);
        }

        // 3. Unsigned refused when override is false.
        try {
            $installer->verifyAndExtract($this->adminWithSudo(), $archive, $target, null, null, self::NOW, allowUnsignedOverride: false);
            self::fail('Expected missing signature refusal.');
        } catch (PackageRejected $e) {
            self::assertSame(PackageRejected::REASON_MISSING_SIGNATURE, $e->reasonCode);
        }

        // 4. Unsigned succeeds ONLY with explicit audited administrator override.
        $overrideResult = $installer->verifyAndExtract(
            $this->adminWithSudo(),
            $archive,
            $target,
            null,
            null,
            self::NOW,
            allowUnsignedOverride: true
        );
        self::assertSame('unsigned_override', $overrideResult['signatureState']);
        self::assertContains('extension.package_unsigned_override', array_column($events, 'action'));
    }

    public function testRefusesPathTraversalAbsolutePathsAndSymlinksWithoutWritingFiles(): void
    {
        [$verifier, $pubB64, $sign] = $this->makeSignerAndVerifier();
        $events = [];
        $installer = new ExtensionPackageInstaller(['release-2026' => $pubB64], $this->makeAudit($events), $verifier);

        $badArchives = [
            'dotdot.zip' => $this->createZip('dotdot.zip', ['good.txt' => 'ok', '../evil.php' => 'pwn']),
            'nested-dotdot.zip' => $this->createZip('nested-dotdot.zip', ['a/../../evil.php' => 'pwn']),
            'absolute.zip' => $this->createZip('absolute.zip', ['/etc/passwd' => 'pwn']),
            'drive.zip' => $this->createZip('drive.zip', ['C:\\evil.php' => 'pwn']),
            'symlink.zip' => $this->createZip('symlink.zip', ['ok.txt' => 'ok'], symlinkEntry: 'link.txt'),
        ];

        foreach ($badArchives as $label => $archivePath) {
            $bytes = file_get_contents($archivePath);
            self::assertIsString($bytes);
            $target = $this->tempDir . DIRECTORY_SEPARATOR . 'out-' . $label;

            try {
                $installer->verifyAndExtract($this->adminWithSudo(), $archivePath, $target, $sign($bytes), 'release-2026', self::NOW);
                self::fail('Expected traversal refusal for ' . $label);
            } catch (PackageRejected $e) {
                self::assertSame(PackageRejected::REASON_TRAVERSAL_ENTRY, $e->reasonCode, $label);
            }

            self::assertDirectoryDoesNotExist($target, 'No files may be extracted on traversal failure: ' . $label);
        }
    }

    public function testSafeModeLockBootsWithoutExtensionsAndCanBeToggledByAdmin(): void
    {
        $events = [];
        $guard = new SafeModeBootGuard($this->makeAudit($events));
        $projectRoot = $this->tempDir . DIRECTORY_SEPARATOR . 'site';
        mkdir($projectRoot, 0700, true);

        $ext = new ExtensionManifest(
            id: 'acme/demo',
            name: 'Demo',
            version: '1.0.0',
            type: 'plugin',
            coreConstraint: '^0.4',
            phpConstraint: '~8.5.0',
            license: 'MIT',
            entrypoint: 'Acme\\Demo\\Module',
        );

        // Normal boot loads active extensions.
        $normal = $guard->filterExtensionsForBoot($projectRoot, [$ext]);
        self::assertFalse($normal['safeMode']);
        self::assertCount(1, $normal['extensions']);

        // Enabling safe mode writes config/safe_mode.lock and boots with ZERO extensions.
        $guard->enable($this->adminWithSudo(), $projectRoot, 'Emergency recovery', self::NOW);
        self::assertTrue($guard->isSafeModeActive($projectRoot));
        self::assertFileExists($projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'safe_mode.lock');

        $safe = $guard->filterExtensionsForBoot($projectRoot, [$ext]);
        self::assertTrue($safe['safeMode']);
        self::assertSame([], $safe['extensions']);

        // Disabling safe mode restores normal boot.
        $guard->disable($this->adminWithSudo(), $projectRoot, self::NOW + 10);
        self::assertFalse($guard->isSafeModeActive($projectRoot));
        self::assertCount(1, $guard->filterExtensionsForBoot($projectRoot, [$ext])['extensions']);
    }
}
