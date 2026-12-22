<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Modules\Installer\HostEnvironment;
use QuestionAnswer\Modules\Installer\HostingPreflightChecker;
use QuestionAnswer\Modules\Installer\SelfHttpProbe;

/**
 * Verifies the reference shared-host baseline profile and migration registry invariants
 * unconditionally on every CI run (REL-001, SEC-J-01).
 */
#[Group('release')]
final class ReleaseProfileTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qacms_rel001_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testReferenceSharedHostProfilePassesPreflightWithoutOptionalDaemons(): void
    {
        $storageDir = $this->tempDir . DIRECTORY_SEPARATOR . 'storage';
        mkdir($storageDir, 0700, true);

        // Stock shared-hosting profile: PHP 8.5, required extensions, 128M memory, no APCu/Redis/Node.
        $checker = new HostingPreflightChecker(
            env: $this->hostEnv(
                phpVersion: PHP_VERSION,
                extensions: ['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'json', 'ctype', 'filter', 'dom', 'zip'],
                memoryBytes: 128 * 1024 * 1024,
            ),
            probe: $this->blockingProbe(),
        );

        $report = $checker->check($storageDir, 'https://community.example');

        self::assertTrue($report->canInstall(), 'Reference shared-host profile must pass preflight.');
        self::assertGreaterThanOrEqual(80500, PHP_VERSION_ID, 'Runtime must be PHP 8.5 or newer.');

        // When running under the CI reference shared-host profile, enforce the live runtime floor.
        if (getenv('QA_HOST_PROFILE') === 'shared-reference') {
            foreach (['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'dom', 'zip'] as $ext) {
                self::assertTrue(extension_loaded($ext), 'CI shared-reference profile must load ' . $ext);
            }
            self::assertFalse(extension_loaded('apcu'), 'Shared-host baseline must not require APCu.');
            self::assertFalse(extension_loaded('redis'), 'Shared-host baseline must not require Redis.');
        }
    }

    public function testPreflightFailsClosedWhenRequiredExtensionOrPrivatePathBlockIsMissing(): void
    {
        $storageDir = $this->tempDir . DIRECTORY_SEPARATOR . 'storage_fail';
        mkdir($storageDir, 0700, true);

        // Negative test 1 (SEC-J-01): missing required pdo_mysql extension blocks install.
        $missingDbExt = (new HostingPreflightChecker(
            env: $this->hostEnv(
                phpVersion: '8.5.0',
                extensions: ['sodium', 'openssl', 'mbstring', 'json', 'ctype', 'filter'],
                memoryBytes: 128 * 1024 * 1024,
            ),
            probe: $this->blockingProbe(),
        ))->check($storageDir, 'https://community.example');

        self::assertFalse($missingDbExt->canInstall(), 'Missing pdo_mysql must fail closed.');

        // Negative test 2 (SEC-J-01): web-accessible private path (HTTP 200) blocks install.
        $exposedPrivatePath = (new HostingPreflightChecker(
            env: $this->hostEnv(
                phpVersion: '8.5.0',
                extensions: ['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'json', 'ctype', 'filter'],
                memoryBytes: 128 * 1024 * 1024,
            ),
            probe: new class implements SelfHttpProbe {
                public function probeStatus(string $url): int
                {
                    return 200;
                }
            },
        ))->check($storageDir, 'https://community.example');

        self::assertFalse($exposedPrivatePath->canInstall(), 'Web-accessible private storage must fail closed.');
    }

    public function testMigrationRegistryIsCompleteUniqueAndMonotonicallyOrdered(): void
    {
        $migrationsFile = dirname(__DIR__, 2) . '/database/migrations.php';
        self::assertFileExists($migrationsFile);

        /** @var list<class-string<Migration>> $classes */
        $classes = require $migrationsFile;
        self::assertNotEmpty($classes);

        $seenVersions = [];
        $previous = '';

        foreach ($classes as $class) {
            self::assertTrue(class_exists($class), 'Migration class must exist: ' . $class);
            $migration = new $class();
            self::assertInstanceOf(Migration::class, $migration);

            $version = $migration->version();
            self::assertNotSame('', $version);
            self::assertArrayNotHasKey($version, $seenVersions, 'Duplicate migration version: ' . $version);
            self::assertGreaterThan($previous, $version, 'Migrations must be monotonically ordered: ' . $version);

            $seenVersions[$version] = true;
            $previous = $version;
        }
    }

    /**
     * @param list<string> $extensions
     */
    private function hostEnv(string $phpVersion, array $extensions, int $memoryBytes): HostEnvironment
    {
        return new class ($phpVersion, $extensions, $memoryBytes) implements HostEnvironment {
            /**
             * @param list<string> $extensions
             */
            public function __construct(
                private readonly string $phpVersion,
                private readonly array $extensions,
                private readonly int $memoryBytes,
            ) {
            }

            public function phpVersion(): string
            {
                return $this->phpVersion;
            }

            public function hasExtension(string $extension): bool
            {
                return in_array($extension, $this->extensions, true);
            }

            public function memoryLimitBytes(): int
            {
                return $this->memoryBytes;
            }

            public function isDirectoryWritable(string $path): bool
            {
                return is_dir($path) && is_writable($path);
            }
        };
    }

    private function blockingProbe(): SelfHttpProbe
    {
        return new class implements SelfHttpProbe {
            public function probeStatus(string $url): int
            {
                return 404;
            }
        };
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
