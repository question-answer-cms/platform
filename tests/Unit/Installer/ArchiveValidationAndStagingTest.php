<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Modules\Installer\ReleaseArchiveEntry;
use QuestionAnswer\Modules\Installer\ReleaseArchiveRejected;
use QuestionAnswer\Modules\Installer\ReleaseArchiveStager;
use QuestionAnswer\Modules\Installer\ReleaseMetadata;
use ZipArchive;

/**
 * Positive and fail-closed negative tests for release archive validation, downgrade refusal,
 * traversal fixture suite, and entry-by-entry staging (UPD-002, SEC-G-02, SEC-G-03).
 */
final class ArchiveValidationAndStagingTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_upd_stage_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testDownloadVerifiedEnforcesSizeAndHashAndStagesCleanEntries(): void
    {
        $archiveBytes = 'simulated-verified-release-archive-bytes';
        $meta = $this->metadata('0.5.0', hash('sha256', $archiveBytes), strlen($archiveBytes));

        $httpClient = $this->stubHttpClient(new Response(200, $archiveBytes));
        $stager = new ReleaseArchiveStager($httpClient);

        $downloadedPath = $this->tempDir . DIRECTORY_SEPARATOR . 'downloads' . DIRECTORY_SEPARATOR . 'release.zip';
        $stager->downloadVerified($meta, $downloadedPath, '0.4.0');
        self::assertFileExists($downloadedPath);
        self::assertSame($archiveBytes, file_get_contents($downloadedPath));

        $stagingDir = $this->tempDir . DIRECTORY_SEPARATOR . 'staging';
        $staged = $stager->stageEntries(
            entries: [
                new ReleaseArchiveEntry('app/', '', isDirectory: true),
                new ReleaseArchiveEntry('app/Version.php', "<?php\n\ndeclare(strict_types=1);\nreturn '0.5.0';\n"),
                new ReleaseArchiveEntry('public/index.php', "<?php\n\ndeclare(strict_types=1);\n"),
            ],
            metadata: $meta,
            stagingDir: $stagingDir,
            currentVersion: '0.4.0',
        );

        self::assertSame(['app/Version.php', 'public/index.php'], $staged->extractedFiles);
        self::assertFileExists($staged->stagingDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Version.php');
        self::assertFileExists($staged->stagingDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php');
    }

    public function testFailClosedRefusesDowngradeAndSameVersion(): void
    {
        $stager = new ReleaseArchiveStager();
        $olderMeta = $this->metadata('0.4.9', str_repeat('a', 64), 1024);
        $sameMeta = $this->metadata('0.5.0', str_repeat('a', 64), 1024);

        foreach ([$olderMeta, $sameMeta] as $candidate) {
            try {
                $stager->assertNotDowngrade('0.5.0', $candidate);
                self::fail(sprintf('Version "%s" must be refused against current "0.5.0".', $candidate->version));
            } catch (ReleaseArchiveRejected $e) {
                self::assertSame(ReleaseArchiveRejected::REASON_DOWNGRADE_REFUSED, $e->reasonCode);
            }
        }
    }

    public function testFailClosedRefusesSizeMismatchAndHashMismatch(): void
    {
        $expectedBytes = 'valid-release-bytes';
        $meta = $this->metadata('0.5.0', hash('sha256', $expectedBytes), strlen($expectedBytes));

        // 1. Wrong byte size
        $wrongSizeStager = new ReleaseArchiveStager($this->stubHttpClient(new Response(200, $expectedBytes . '!')));
        try {
            $wrongSizeStager->downloadVerified($meta, $this->tempDir . '/bad-size.zip', '0.4.0');
            self::fail('Size mismatch must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_SIZE_MISMATCH, $e->reasonCode);
        }

        // 2. Same size, tampered bytes (hash mismatch)
        $tamperedBytes = str_repeat('X', strlen($expectedBytes));
        $wrongHashStager = new ReleaseArchiveStager($this->stubHttpClient(new Response(200, $tamperedBytes)));
        try {
            $wrongHashStager->downloadVerified($meta, $this->tempDir . '/bad-hash.zip', '0.4.0');
            self::fail('SHA-256 mismatch must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_HASH_MISMATCH, $e->reasonCode);
        }
    }

    public function testFailClosedTraversalSymlinkAndHardLinkFixtureSuite(): void
    {
        $stager = new ReleaseArchiveStager();
        $meta = $this->metadata('0.5.0', str_repeat('b', 64), 512);

        $maliciousFixtures = [
            'parent traversal' => [new ReleaseArchiveEntry('../escape.php', '<?php'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'nested traversal' => [new ReleaseArchiveEntry('app/../../etc/passwd', 'root'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'absolute unix path' => [new ReleaseArchiveEntry('/etc/cron.d/pwn', 'x'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'backslash traversal' => [new ReleaseArchiveEntry('app\\..\\evil.php', 'x'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'windows drive path' => [new ReleaseArchiveEntry('C:/Windows/evil.dll', 'x'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'dot segment' => [new ReleaseArchiveEntry('app/./file.php', 'x'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'null byte' => [new ReleaseArchiveEntry("app/ok.php\0.txt", 'x'), ReleaseArchiveRejected::REASON_PATH_TRAVERSAL],
            'symlink entry' => [new ReleaseArchiveEntry('app/link.php', '/etc/passwd', isSymlink: true), ReleaseArchiveRejected::REASON_LINK_FORBIDDEN],
            'hard link entry' => [new ReleaseArchiveEntry('app/hard.php', '/etc/passwd', isHardLink: true), ReleaseArchiveRejected::REASON_LINK_FORBIDDEN],
        ];

        $index = 0;
        foreach ($maliciousFixtures as $label => [$badEntry, $expectedReason]) {
            $stagingDir = $this->tempDir . DIRECTORY_SEPARATOR . 'fixture_' . $index++;
            try {
                $stager->stageEntries(
                    entries: [
                        new ReleaseArchiveEntry('app/legit.php', '<?php'),
                        $badEntry,
                    ],
                    metadata: $meta,
                    stagingDir: $stagingDir,
                    currentVersion: '0.4.0',
                );
                self::fail(sprintf('Fixture "%s" must be refused.', $label));
            } catch (ReleaseArchiveRejected $e) {
                self::assertSame($expectedReason, $e->reasonCode, sprintf('Unexpected reason for fixture "%s".', $label));
                self::assertDirectoryDoesNotExist($stagingDir, 'Failed staging must clean up partial extraction.');
            }
        }
    }

    public function testFailClosedEnforcesUncompressedSizeCapAgainstZipBombs(): void
    {
        $stager = new ReleaseArchiveStager(maxUncompressedBytes: 64);
        $meta = $this->metadata('0.5.0', str_repeat('c', 64), 32);
        $stagingDir = $this->tempDir . DIRECTORY_SEPARATOR . 'bomb';

        try {
            $stager->stageEntries(
                entries: [new ReleaseArchiveEntry('app/huge.txt', str_repeat('A', 128))],
                metadata: $meta,
                stagingDir: $stagingDir,
                currentVersion: '0.4.0',
            );
            self::fail('Oversized uncompressed payload must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_INVALID_ARCHIVE, $e->reasonCode);
            self::assertDirectoryDoesNotExist($stagingDir);
        }
    }

    public function testStageZipFileExtractsSafeZipAndRefusesZipWithSymlinkWhenZipExtLoaded(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('ext-zip is not enabled in this PHP runtime.');
        }

        $safeZipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'safe.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($safeZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('app/Release.php', "<?php\n\ndeclare(strict_types=1);\n");
        $zip->close();

        $hash = hash_file('sha256', $safeZipPath);
        $size = filesize($safeZipPath);
        self::assertIsString($hash);
        self::assertIsInt($size);

        $stager = new ReleaseArchiveStager();
        $staged = $stager->stageZipFile(
            $safeZipPath,
            $this->metadata('0.5.0', $hash, $size),
            $this->tempDir . DIRECTORY_SEPARATOR . 'zip_stage',
            '0.4.0',
        );
        self::assertSame(['app/Release.php'], $staged->extractedFiles);

        // Symlink inside real ZIP (Unix external attribute 0120777 << 16) must be refused
        $symlinkZipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'symlink.zip';
        $badZip = new ZipArchive();
        self::assertTrue($badZip->open($symlinkZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $badZip->addFromString('app/evil-link', '/etc/passwd');
        $badZip->setExternalAttributesName('app/evil-link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $badZip->close();

        $badHash = hash_file('sha256', $symlinkZipPath);
        $badSize = filesize($symlinkZipPath);
        self::assertIsString($badHash);
        self::assertIsInt($badSize);

        try {
            $stager->stageZipFile(
                $symlinkZipPath,
                $this->metadata('0.5.0', $badHash, $badSize),
                $this->tempDir . DIRECTORY_SEPARATOR . 'zip_bad_stage',
                '0.4.0',
            );
            self::fail('ZIP containing a Unix symlink entry must be refused.');
        } catch (ReleaseArchiveRejected $e) {
            self::assertSame(ReleaseArchiveRejected::REASON_LINK_FORBIDDEN, $e->reasonCode);
        }
    }

    private function metadata(string $version, string $sha256, int $sizeBytes): ReleaseMetadata
    {
        return new ReleaseMetadata(
            version: $version,
            minCoreVersion: '0.4.0',
            minPhpVersion: '8.5.0',
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            expiresAt: 1_900_000_000,
            downloadUrl: 'https://releases.questionanswer.dev/qa-cms-' . $version . '.zip',
            keyId: 'release-2026',
        );
    }

    private function stubHttpClient(Response $response): OutboundHttpClient
    {
        return new class ($response) implements OutboundHttpClient {
            public function __construct(private readonly Response $response)
            {
            }

            public function send(
                string $method,
                string $url,
                array $headers = [],
                string $body = '',
                int $timeoutSec = 10,
                int $maxBodyBytes = 1048576,
            ): Response {
                return $this->response;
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
