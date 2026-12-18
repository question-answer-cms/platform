<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * Builds deterministic production release ZIP packages containing only production code,
 * compiled artifacts, and a classmap-authoritative Composer autoloader—excluding tests,
 * tools, VCS metadata, dev configs, secrets, and symlinks—along with a `.sha256` checksum
 * file and an Ed25519-signed release metadata envelope compatible with
 * `SignedReleaseMetadataVerifier` and `ReleaseArchiveStager` (INS-006).
 */
final class ReleaseArchiveBuilder
{
    /**
     * Allow-listed production top-level directories included in release archives.
     *
     * @var list<string>
     */
    public const ALLOWED_DIRECTORIES = [
        'app',
        'config',
        'database',
        'public',
        'resources',
        'storage/compiled',
        'vendor',
    ];

    /**
     * Allow-listed root-level files included when present.
     *
     * @var list<string>
     */
    public const ALLOWED_ROOT_FILES = [
        'composer.json',
        'LICENSE',
    ];

    /**
     * Top-level directory names and filenames that must never appear in a release ZIP.
     *
     * @var list<string>
     */
    public const FORBIDDEN_PREFIXES = [
        'tests',
        'tools',
        'docs',
        'specs',
        'node_modules',
        '.git',
        '.github',
        '.env',
        'phpunit.xml',
        'phpunit.xml.dist',
        'phpstan.neon',
        'phpstan.neon.dist',
        'phpcs.xml',
        'phpcs.xml.dist',
    ];

    private const SEMVER_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/';

    public function __construct(
        private readonly Ed25519ReleaseSigner $signer,
        private readonly string $keyId,
    ) {
        if (trim($this->keyId) === '') {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_INVALID_PARAMETERS,
                'signing keyId must not be empty',
            );
        }
    }

    /**
     * Build a signed production release ZIP, `.sha256` checksum file, and `.metadata.json`
     * envelope from a prepared production source directory.
     *
     * @throws ReleasePackageRejected
     */
    public function build(
        string $sourceDir,
        string $outputDir,
        string $version,
        string $minCoreVersion,
        string $minPhpVersion,
        int $expiresAt,
        string $downloadUrl,
        string $releaseNotes = '',
    ): ReleasePackageResult {
        $this->validateParameters($sourceDir, $version, $minCoreVersion, $minPhpVersion, $expiresAt, $downloadUrl);

        $realSource = realpath($sourceDir);
        if ($realSource === false || !is_dir($realSource)) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_INVALID_PARAMETERS,
                'source directory does not exist',
            );
        }

        $this->assertProductionReadiness($realSource);

        if (!is_dir($outputDir) && !@mkdir($outputDir, 0750, true) && !is_dir($outputDir)) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                sprintf('unable to create output directory "%s"', $outputDir),
            );
        }

        $collected = $this->collectFiles($realSource);
        $includedFiles = $collected['included'];
        $excludedPaths = $collected['excluded'];

        if ($includedFiles === []) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_MISSING_REQUIRED_ARTIFACT,
                'no production files were collected for packaging',
            );
        }

        $zipFilename = sprintf('qacms-%s.zip', $version);
        $zipPath = rtrim($outputDir, "/\\") . DIRECTORY_SEPARATOR . $zipFilename;
        $checksumPath = $zipPath . '.sha256';
        $metadataPath = $zipPath . '.metadata.json';

        $this->writeZip($realSource, $zipPath, $includedFiles);

        $sha256 = hash_file('sha256', $zipPath);
        $sizeBytes = filesize($zipPath);

        if ($sha256 === false || $sizeBytes === false || $sizeBytes <= 0) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                'failed to compute release archive checksum or size',
            );
        }

        if (@file_put_contents($checksumPath, $sha256 . '  ' . $zipFilename . "\n", LOCK_EX) === false) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                'failed to write SHA-256 checksum file',
            );
        }

        $payloadJson = json_encode(
            [
                'version' => $version,
                'minCoreVersion' => $minCoreVersion,
                'minPhpVersion' => $minPhpVersion,
                'sha256' => $sha256,
                'sizeBytes' => $sizeBytes,
                'expiresAt' => $expiresAt,
                'downloadUrl' => $downloadUrl,
                'releaseNotes' => $releaseNotes,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        $signatureBytes = $this->signer->sign($payloadJson);
        if (strlen($signatureBytes) !== 64) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                'signer returned a signature that is not 64 bytes',
            );
        }

        $signatureHex = bin2hex($signatureBytes);
        $signedMetadataJson = json_encode(
            [
                'keyId' => $this->keyId,
                'signature' => $signatureHex,
                'payload' => $payloadJson,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        if (@file_put_contents($metadataPath, $signedMetadataJson . "\n", LOCK_EX) === false) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                'failed to write signed release metadata file',
            );
        }

        return new ReleasePackageResult(
            version: $version,
            zipPath: $zipPath,
            checksumPath: $checksumPath,
            metadataPath: $metadataPath,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            signatureHex: $signatureHex,
            signedMetadataJson: $signedMetadataJson,
            includedFiles: $includedFiles,
            excludedPaths: $excludedPaths,
        );
    }

    /**
     * Verify a release ZIP against its `.sha256` checksum file using constant-time comparison.
     */
    public static function verifyChecksumFile(string $zipPath, string $checksumPath): bool
    {
        if (!is_file($zipPath) || !is_file($checksumPath)) {
            return false;
        }

        $raw = @file_get_contents($checksumPath);
        if (!is_string($raw)) {
            return false;
        }

        $line = trim($raw);
        if (preg_match('/^([0-9a-f]{64})\s+\*?([^\s]+)$/', $line, $matches) !== 1) {
            return false;
        }

        $expectedHash = $matches[1];
        $expectedName = $matches[2];

        if ($expectedName !== basename($zipPath)) {
            return false;
        }

        $actualHash = hash_file('sha256', $zipPath);

        return is_string($actualHash) && hash_equals($expectedHash, $actualHash);
    }

    private function validateParameters(
        string $sourceDir,
        string $version,
        string $minCoreVersion,
        string $minPhpVersion,
        int $expiresAt,
        string $downloadUrl,
    ): void {
        if (trim($sourceDir) === '') {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_INVALID_PARAMETERS,
                'sourceDir must not be empty',
            );
        }

        foreach (['version' => $version, 'minCoreVersion' => $minCoreVersion, 'minPhpVersion' => $minPhpVersion] as $label => $value) {
            if (preg_match(self::SEMVER_PATTERN, $value) !== 1) {
                throw ReleasePackageRejected::because(
                    ReleasePackageRejected::REASON_INVALID_PARAMETERS,
                    sprintf('%s must be a valid SemVer string, got "%s"', $label, $value),
                );
            }
        }

        if ($expiresAt <= 0) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_INVALID_PARAMETERS,
                'expiresAt must be a positive UNIX timestamp',
            );
        }

        if (!str_starts_with($downloadUrl, 'https://')) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_INVALID_PARAMETERS,
                'downloadUrl must use https://',
            );
        }
    }

    /**
     * Enforce required production artifacts and classmap-authoritative autoloader before packaging.
     */
    private function assertProductionReadiness(string $realSource): void
    {
        $requiredFiles = [
            'public/index.php',
            'vendor/autoload.php',
            'vendor/composer/autoload_classmap.php',
            'vendor/composer/autoload_real.php',
        ];

        foreach ($requiredFiles as $relative) {
            $full = $realSource . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (!is_file($full) || is_link($full)) {
                throw ReleasePackageRejected::because(
                    ReleasePackageRejected::REASON_MISSING_REQUIRED_ARTIFACT,
                    sprintf('required production file "%s" is missing', $relative),
                );
            }
        }

        $autoloadReal = @file_get_contents($realSource . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'autoload_real.php');
        if (!is_string($autoloadReal) || !str_contains($autoloadReal, 'setClassMapAuthoritative(true)')) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_NON_AUTHORITATIVE_AUTOLOADER,
                'Composer autoloader must be generated with --classmap-authoritative',
            );
        }

        $compiledDir = $realSource . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'compiled';
        if (!is_dir($compiledDir) || !$this->directoryHasRegularFiles($compiledDir)) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_MISSING_REQUIRED_ARTIFACT,
                'storage/compiled/ must contain deploy-time compiled artifacts',
            );
        }
    }

    private function directoryHasRegularFiles(string $dir): bool
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo && $item->isFile() && !$item->isLink()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect allow-listed production files and record excluded top-level paths.
     *
     * @return array{included: list<string>, excluded: list<string>}
     */
    private function collectFiles(string $realSource): array
    {
        $included = [];
        $excluded = [];

        $topEntries = scandir($realSource);
        if (is_array($topEntries)) {
            foreach ($topEntries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                if ($this->isForbiddenPath($entry)) {
                    $excluded[] = $entry;
                }
            }
        }

        foreach (self::ALLOWED_ROOT_FILES as $rootFile) {
            $full = $realSource . DIRECTORY_SEPARATOR . $rootFile;
            if (is_link($full)) {
                throw ReleasePackageRejected::because(
                    ReleasePackageRejected::REASON_SYMLINK_NOT_ALLOWED,
                    sprintf('symlink "%s" is not allowed in release packages', $rootFile),
                );
            }

            if (is_file($full)) {
                $included[] = $rootFile;
            }
        }

        foreach (self::ALLOWED_DIRECTORIES as $allowedDir) {
            $dirFull = $realSource . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $allowedDir);
            if (!file_exists($dirFull)) {
                continue;
            }

            if (is_link($dirFull)) {
                throw ReleasePackageRejected::because(
                    ReleasePackageRejected::REASON_SYMLINK_NOT_ALLOWED,
                    sprintf('symlink directory "%s" is not allowed in release packages', $allowedDir),
                );
            }

            if (!is_dir($dirFull)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dirFull, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }

                $relative = ltrim(
                    str_replace('\\', '/', substr($item->getPathname(), strlen($realSource))),
                    '/',
                );

                if ($item->isLink()) {
                    throw ReleasePackageRejected::because(
                        ReleasePackageRejected::REASON_SYMLINK_NOT_ALLOWED,
                        sprintf('symlink "%s" is not allowed in release packages', $relative),
                    );
                }

                if ($this->isForbiddenPath($relative)) {
                    $excluded[] = $relative;
                    continue;
                }

                if ($item->isFile()) {
                    $included[] = $relative;
                }
            }
        }

        sort($included, SORT_STRING);
        $excluded = array_values(array_unique($excluded));
        sort($excluded, SORT_STRING);

        return [
            'included' => $included,
            'excluded' => $excluded,
        ];
    }

    private function isForbiddenPath(string $relativePath): bool
    {
        $normalized = ltrim(str_replace('\\', '/', $relativePath), '/');
        $segments = explode('/', $normalized);
        $base = $segments[count($segments) - 1];

        foreach (self::FORBIDDEN_PREFIXES as $forbidden) {
            if ($normalized === $forbidden || str_starts_with($normalized, $forbidden . '/')) {
                return true;
            }
        }

        if (str_starts_with($base, '.env') || $base === '.DS_Store' || $base === 'Thumbs.db') {
            return true;
        }

        if (
            str_ends_with($base, '.bak')
            || str_ends_with($base, '.orig')
            || str_ends_with($base, '.swp')
        ) {
            return true;
        }

        // Exclude nested test/VCS directories inside vendor packages as well.
        foreach ($segments as $segment) {
            if ($segment === '.git' || $segment === '.github') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $includedFiles
     */
    private function writeZip(string $realSource, string $zipPath, array $includedFiles): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                'ext-zip is required to build release ZIP archives',
            );
        }

        $zip = new ZipArchive();
        $openResult = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openResult !== true) {
            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                sprintf('ZipArchive::open failed with code %d', $openResult),
            );
        }

        foreach ($includedFiles as $relative) {
            if ($this->isForbiddenPath($relative)) {
                $zip->close();
                @unlink($zipPath);

                throw ReleasePackageRejected::because(
                    ReleasePackageRejected::REASON_FORBIDDEN_ENTRY,
                    sprintf('forbidden file "%s" cannot be added to release archive', $relative),
                );
            }

            $fullPath = $realSource . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (!$zip->addFile($fullPath, $relative)) {
                $zip->close();
                @unlink($zipPath);

                throw ReleasePackageRejected::because(
                    ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                    sprintf('failed to add "%s" to release archive', $relative),
                );
            }
        }

        if (!$zip->close()) {
            @unlink($zipPath);

            throw ReleasePackageRejected::because(
                ReleasePackageRejected::REASON_ARCHIVE_BUILD_FAILED,
                'failed to finalize release archive',
            );
        }
    }
}
