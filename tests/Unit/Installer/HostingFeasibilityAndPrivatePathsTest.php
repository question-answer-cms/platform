<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Installer\DoctorCommand;
use QuestionAnswer\Modules\Installer\HostEnvironment;
use QuestionAnswer\Modules\Installer\HostingPreflightChecker;
use QuestionAnswer\Modules\Installer\PreflightCheckResult;
use QuestionAnswer\Modules\Installer\PreflightPageRenderer;
use QuestionAnswer\Modules\Installer\RuntimeHostEnvironment;
use QuestionAnswer\Modules\Installer\SelfHttpProbe;

/**
 * Verifies INS-001: hosting feasibility checks (PHP >= 8.5, required/optional extensions,
 * memory_limit >= 128M, writable storage/) and HTTP self-probe blocking installation when
 * storage/, config/, or .env answers publicly over HTTP, via both preflight page and doctor CLI.
 */
final class HostingFeasibilityAndPrivatePathsTest extends TestCase
{
    /**
     * @param list<string>       $loadedExtensions
     * @param array<string, int> $httpStatuses
     */
    private function createChecker(
        string $phpVersion = '8.5.4',
        array $loadedExtensions = ['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'intl', 'zip', 'curl', 'apcu', 'gd'],
        int $memoryBytes = 268435456,
        bool $storageWritable = true,
        array $httpStatuses = [
            'https://qa.example/storage/' => 404,
            'https://qa.example/config/' => 403,
            'https://qa.example/.env' => 404,
        ],
    ): HostingPreflightChecker {
        $env = new class ($phpVersion, $loadedExtensions, $memoryBytes, $storageWritable) implements HostEnvironment {
            /**
             * @param list<string> $loadedExtensions
             */
            public function __construct(
                private readonly string $phpVersion,
                private readonly array $loadedExtensions,
                private readonly int $memoryBytes,
                private readonly bool $storageWritable,
            ) {
            }

            public function phpVersion(): string
            {
                return $this->phpVersion;
            }

            public function hasExtension(string $extension): bool
            {
                return in_array($extension, $this->loadedExtensions, true);
            }

            public function memoryLimitBytes(): int
            {
                return $this->memoryBytes;
            }

            public function isDirectoryWritable(string $path): bool
            {
                return $this->storageWritable;
            }
        };

        $probe = new class ($httpStatuses) implements SelfHttpProbe {
            /**
             * @param array<string, int> $statuses
             */
            public function __construct(private readonly array $statuses)
            {
            }

            public function probeStatus(string $url): int
            {
                return $this->statuses[$url] ?? 404;
            }
        };

        return new HostingPreflightChecker($env, $probe);
    }

    public function testHealthyHostPassesAllChecksAndRendersReadyPreflightAndDoctor(): void
    {
        $checker = $this->createChecker();
        $report = $checker->check('/var/www/qa/storage', 'https://qa.example');

        self::assertTrue($report->canInstall());
        self::assertFalse($report->hasExposedPrivatePath());
        self::assertSame([], $report->blockingFailures());
        self::assertSame([], $report->warnings());

        $response = (new PreflightPageRenderer())->render($report);
        self::assertSame(200, $response->status);
        self::assertSame('no-store, private', $response->headers['Cache-Control'] ?? null);
        self::assertStringContainsString('You may continue installation.', $response->body);

        $cli = (new DoctorCommand($checker))->run('/var/www/qa/storage', ['--url=https://qa.example']);
        self::assertSame(0, $cli['exitCode']);
        self::assertStringContainsString('Result: READY', $cli['output']);
    }

    public function testOldPhpVersionBlocksInstallation(): void
    {
        $report = $this->createChecker(phpVersion: '8.4.12')->check('/var/www/qa/storage', 'https://qa.example');

        self::assertFalse($report->canInstall());
        $failures = $report->blockingFailures();
        self::assertCount(1, $failures);
        self::assertSame('php_version', $failures[0]->id);
        self::assertNotNull($failures[0]->remediation);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredExtensionProvider(): iterable
    {
        foreach (HostingPreflightChecker::REQUIRED_EXTENSIONS as $ext) {
            yield $ext => [$ext];
        }
    }

    #[DataProvider('requiredExtensionProvider')]
    public function testMissingRequiredExtensionBlocksInstallation(string $missingExt): void
    {
        $loaded = array_values(array_diff(
            ['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'intl', 'zip', 'curl', 'apcu', 'gd'],
            [$missingExt],
        ));

        $report = $this->createChecker(loadedExtensions: $loaded)->check('/var/www/qa/storage', 'https://qa.example');

        self::assertFalse($report->canInstall());
        $failures = $report->blockingFailures();
        self::assertCount(1, $failures);
        self::assertSame('ext_' . $missingExt, $failures[0]->id);
    }

    public function testMissingOptionalExtensionsWarnWithoutBlockingInstallation(): void
    {
        $report = $this->createChecker(loadedExtensions: ['pdo_mysql', 'sodium', 'openssl', 'mbstring'])
            ->check('/var/www/qa/storage', 'https://qa.example');

        self::assertTrue($report->canInstall());
        self::assertCount(5, $report->warnings());
    }

    public function testLowMemoryBlocksAndUnlimitedMemoryPasses(): void
    {
        $low = $this->createChecker(memoryBytes: 64 * 1024 * 1024)->check('/var/www/qa/storage', 'https://qa.example');
        self::assertFalse($low->canInstall());
        self::assertSame('memory_limit', $low->blockingFailures()[0]->id);

        $unlimited = $this->createChecker(memoryBytes: -1)->check('/var/www/qa/storage', 'https://qa.example');
        self::assertTrue($unlimited->canInstall());

        self::assertSame(134217728, RuntimeHostEnvironment::parseMemoryLimit('128M'));
        self::assertSame(1073741824, RuntimeHostEnvironment::parseMemoryLimit('1G'));
        self::assertSame(524288, RuntimeHostEnvironment::parseMemoryLimit('512K'));
        self::assertSame(-1, RuntimeHostEnvironment::parseMemoryLimit('-1'));
    }

    public function testUnwritableStorageBlocksInstallation(): void
    {
        $report = $this->createChecker(storageWritable: false)->check('/var/www/qa/storage', 'https://qa.example');

        self::assertFalse($report->canInstall());
        self::assertSame('storage_writable', $report->blockingFailures()[0]->id);
        self::assertNotNull($report->blockingFailures()[0]->remediation);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function exposedPrivatePathProvider(): iterable
    {
        yield 'public storage/ directory (200)' => ['storage', 'https://qa.example/storage/', 200];
        yield 'public config/ directory (200)' => ['config', 'https://qa.example/config/', 200];
        yield 'public .env file (200)' => ['env', 'https://qa.example/.env', 200];
        yield 'redirecting .env file (302)' => ['env', 'https://qa.example/.env', 302];
    }

    #[DataProvider('exposedPrivatePathProvider')]
    public function testExposedPrivatePathStopsInstallationWithRemediation(
        string $key,
        string $exposedUrl,
        int $status,
    ): void {
        $statuses = [
            'https://qa.example/storage/' => 404,
            'https://qa.example/config/' => 404,
            'https://qa.example/.env' => 404,
        ];
        $statuses[$exposedUrl] = $status;

        $checker = $this->createChecker(httpStatuses: $statuses);
        $report = $checker->check('/var/www/qa/storage', 'https://qa.example');

        self::assertFalse($report->canInstall());
        self::assertTrue($report->hasExposedPrivatePath());

        $failures = $report->blockingFailures();
        self::assertCount(1, $failures);
        self::assertSame('private_path_' . $key, $failures[0]->id);
        self::assertSame(PreflightCheckResult::STATUS_FAIL, $failures[0]->status);
        self::assertNotNull($failures[0]->remediation);
        self::assertStringContainsString('DocumentRoot', $failures[0]->remediation);

        $page = (new PreflightPageRenderer())->render($report);
        self::assertSame(503, $page->status);
        self::assertStringContainsString('Installation is blocked', $page->body);
        self::assertStringContainsString('DocumentRoot', $page->body);

        $cli = (new DoctorCommand($checker))->run('/var/www/qa/storage', ['--url=https://qa.example']);
        self::assertSame(1, $cli['exitCode']);
        self::assertStringContainsString('Result: BLOCKED', $cli['output']);
        self::assertStringContainsString('Fix:', $cli['output']);
    }
}
