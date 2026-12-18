<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Security\AuditLogger;
use ZipArchive;

/**
 * Performs size-bounded, hash-verified release downloads and fail-closed entry-by-entry
 * archive staging, refusing downgrades, traversal paths, symlinks, and hard links (UPD-002, SEC-G-02, SEC-G-03).
 */
final class ReleaseArchiveStager
{
    public const DEFAULT_MAX_DOWNLOAD_BYTES = 268435456;
    public const DEFAULT_MAX_UNCOMPRESSED_BYTES = 536870912;
    public const DEFAULT_MAX_ENTRIES = 10000;

    private const UNIX_TYPE_MASK = 0170000;
    private const UNIX_SYMLINK_TYPE = 0120000;

    public function __construct(
        private readonly ?OutboundHttpClient $httpClient = null,
        private readonly ?AuditLogger $audit = null,
        private readonly int $maxDownloadBytes = self::DEFAULT_MAX_DOWNLOAD_BYTES,
        private readonly int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ) {
    }

    /**
     * Refuse any update whose target version is older than or equal to the running version (SEC-G-02).
     *
     * @throws ReleaseArchiveRejected
     */
    public function assertNotDowngrade(string $currentVersion, ReleaseMetadata $metadata): void
    {
        if (version_compare($metadata->version, $currentVersion, '<=')) {
            $this->audit?->record('updater.archive.stage', null, 'release', $metadata->version, 'denied', [
                'reason' => ReleaseArchiveRejected::REASON_DOWNGRADE_REFUSED,
                'current_version' => $currentVersion,
            ]);

            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_DOWNGRADE_REFUSED,
                sprintf('target version "%s" is not newer than current version "%s"', $metadata->version, $currentVersion),
            );
        }
    }

    /**
     * Download a release archive through OutboundHttpClient with strict byte cap and SHA-256 verification.
     *
     * @throws ReleaseArchiveRejected
     */
    public function downloadVerified(
        ReleaseMetadata $metadata,
        string $destinationFile,
        string $currentVersion,
    ): string {
        $this->assertNotDowngrade($currentVersion, $metadata);

        if ($this->httpClient === null) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                'OutboundHttpClient is required to download release archives',
            );
        }

        if ($metadata->sizeBytes <= 0 || $metadata->sizeBytes > $this->maxDownloadBytes) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_SIZE_MISMATCH,
                sprintf('declared size %d exceeds download limit %d', $metadata->sizeBytes, $this->maxDownloadBytes),
            );
        }

        $response = $this->httpClient->send(
            method: 'GET',
            url: $metadata->downloadUrl,
            headers: ['Accept' => 'application/zip, application/octet-stream'],
            timeoutSec: 30,
            maxBodyBytes: $metadata->sizeBytes,
        );

        if ($response->status < 200 || $response->status >= 300) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                sprintf('download failed with HTTP status %d', $response->status),
            );
        }

        $actualSize = strlen($response->body);
        if ($actualSize !== $metadata->sizeBytes) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_SIZE_MISMATCH,
                sprintf('downloaded %d bytes, expected %d bytes', $actualSize, $metadata->sizeBytes),
            );
        }

        $actualHash = hash('sha256', $response->body);
        if (!hash_equals($metadata->sha256, $actualHash)) {
            $this->audit?->record('updater.archive.verify', null, 'release', $metadata->version, 'denied', [
                'reason' => ReleaseArchiveRejected::REASON_HASH_MISMATCH,
            ]);

            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_HASH_MISMATCH,
                'downloaded archive SHA-256 does not match signed metadata',
            );
        }

        $parentDir = dirname($destinationFile);
        if (!is_dir($parentDir) && !mkdir($parentDir, 0700, true) && !is_dir($parentDir)) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                'unable to create download directory',
            );
        }

        if (file_put_contents($destinationFile, $response->body, LOCK_EX) === false) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                'unable to persist downloaded archive',
            );
        }

        return $destinationFile;
    }

    /**
     * Verify a local release archive file's size and SHA-256 against signed metadata.
     *
     * @throws ReleaseArchiveRejected
     */
    public function verifyArchiveFile(
        string $archivePath,
        ReleaseMetadata $metadata,
        string $currentVersion,
    ): void {
        $this->assertNotDowngrade($currentVersion, $metadata);

        if (!is_file($archivePath)) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                sprintf('archive file "%s" does not exist', $archivePath),
            );
        }

        $actualSize = filesize($archivePath);
        if ($actualSize === false || $actualSize !== $metadata->sizeBytes || $actualSize > $this->maxDownloadBytes) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_SIZE_MISMATCH,
                sprintf('archive size mismatch (expected %d bytes)', $metadata->sizeBytes),
            );
        }

        $actualHash = hash_file('sha256', $archivePath);
        if ($actualHash === false || !hash_equals($metadata->sha256, $actualHash)) {
            $this->audit?->record('updater.archive.verify', null, 'release', $metadata->version, 'denied', [
                'reason' => ReleaseArchiveRejected::REASON_HASH_MISMATCH,
            ]);

            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_HASH_MISMATCH,
                'archive file SHA-256 does not match signed metadata',
            );
        }
    }

    /**
     * Verify and stage a ZIP release archive entry by entry into $stagingDir (SEC-G-03).
     *
     * @throws ReleaseArchiveRejected
     */
    public function stageZipFile(
        string $archivePath,
        ReleaseMetadata $metadata,
        string $stagingDir,
        string $currentVersion,
    ): StagedRelease {
        $this->verifyArchiveFile($archivePath, $metadata, $currentVersion);

        if (!class_exists(ZipArchive::class)) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                'PHP zip extension is required to extract ZIP release archives',
            );
        }

        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                'unable to open ZIP archive',
            );
        }

        try {
            $count = $zip->numFiles;
            if ($count <= 0 || $count > $this->maxEntries) {
                throw ReleaseArchiveRejected::because(
                    ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                    sprintf('archive entry count %d is outside allowed bounds (1..%d)', $count, $this->maxEntries),
                );
            }

            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                        sprintf('unable to read entry name at index %d', $i),
                    );
                }

                $opsys = 0;
                $attr = 0;
                $isSymlink = false;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                    $unixMode = ($attr >> 16) & self::UNIX_TYPE_MASK;
                    if ($unixMode === self::UNIX_SYMLINK_TYPE) {
                        $isSymlink = true;
                    }
                }

                $isDir = str_ends_with($name, '/');
                $contents = $isDir ? '' : $zip->getFromIndex($i);
                if (!$isDir && !is_string($contents)) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                        sprintf('unable to read entry contents for "%s"', $name),
                    );
                }

                $entries[] = new ReleaseArchiveEntry(
                    name: $name,
                    contents: $isDir ? '' : (string) $contents,
                    isDirectory: $isDir,
                    isSymlink: $isSymlink,
                    isHardLink: false,
                );
            }
        } finally {
            $zip->close();
        }

        return $this->stageEntries($entries, $metadata, $stagingDir, $currentVersion);
    }

    /**
     * Validate and extract archive entries one by one into $stagingDir, rolling back on any violation (SEC-G-03).
     *
     * @param list<ReleaseArchiveEntry> $entries
     *
     * @throws ReleaseArchiveRejected
     */
    public function stageEntries(
        array $entries,
        ReleaseMetadata $metadata,
        string $stagingDir,
        string $currentVersion,
    ): StagedRelease {
        $this->assertNotDowngrade($currentVersion, $metadata);

        $count = count($entries);
        if ($count === 0 || $count > $this->maxEntries) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                sprintf('archive entry count %d is outside allowed bounds (1..%d)', $count, $this->maxEntries),
            );
        }

        if (is_dir($stagingDir)) {
            $this->removeDirectory($stagingDir);
        }

        if (!mkdir($stagingDir, 0700, true) && !is_dir($stagingDir)) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                'unable to create staging directory',
            );
        }

        $realStaging = realpath($stagingDir);
        if ($realStaging === false) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_STAGING_FAILED,
                'unable to resolve staging directory path',
            );
        }
        $normalizedStaging = rtrim(str_replace('\\', '/', $realStaging), '/') . '/';

        $extractedFiles = [];
        $totalBytes = 0;

        try {
            foreach ($entries as $entry) {
                if ($entry->isSymlink || $entry->isHardLink) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_LINK_FORBIDDEN,
                        sprintf('symlinks and hard links are forbidden in release archives ("%s")', $entry->name),
                    );
                }

                $safeRelPath = $this->validateEntryPath($entry->name, $entry->isDirectory);

                if ($entry->isDirectory) {
                    $targetDir = $realStaging . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRelPath);
                    if (!is_dir($targetDir) && !mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
                        throw ReleaseArchiveRejected::because(
                            ReleaseArchiveRejected::REASON_STAGING_FAILED,
                            sprintf('unable to create directory "%s"', $safeRelPath),
                        );
                    }
                    continue;
                }

                $entryBytes = strlen($entry->contents);
                $totalBytes += $entryBytes;
                if ($totalBytes > $this->maxUncompressedBytes) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_INVALID_ARCHIVE,
                        sprintf('uncompressed archive size exceeds limit of %d bytes', $this->maxUncompressedBytes),
                    );
                }

                $targetFile = $realStaging . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRelPath);
                $parentDir = dirname($targetFile);
                if (!is_dir($parentDir) && !mkdir($parentDir, 0700, true) && !is_dir($parentDir)) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_STAGING_FAILED,
                        sprintf('unable to create parent directory for "%s"', $safeRelPath),
                    );
                }

                $realParent = realpath($parentDir);
                $normalizedParent = $realParent === false ? '' : rtrim(str_replace('\\', '/', $realParent), '/') . '/';
                if ($realParent === false || !str_starts_with($normalizedParent, $normalizedStaging)) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_PATH_TRAVERSAL,
                        sprintf('entry "%s" escapes staging directory', $entry->name),
                    );
                }

                if (file_put_contents($targetFile, $entry->contents, LOCK_EX) === false) {
                    throw ReleaseArchiveRejected::because(
                        ReleaseArchiveRejected::REASON_STAGING_FAILED,
                        sprintf('unable to write staged file "%s"', $safeRelPath),
                    );
                }

                $extractedFiles[] = $safeRelPath;
            }
        } catch (ReleaseArchiveRejected $e) {
            $this->removeDirectory($stagingDir);
            $this->audit?->record('updater.archive.stage', null, 'release', $metadata->version, 'denied', [
                'reason' => $e->reasonCode,
            ]);

            throw $e;
        }

        sort($extractedFiles);

        $this->audit?->record('updater.archive.stage', null, 'release', $metadata->version, 'success', [
            'files' => count($extractedFiles),
            'bytes' => $totalBytes,
        ]);

        return new StagedRelease(
            metadata: $metadata,
            stagingDir: $realStaging,
            extractedFiles: $extractedFiles,
            totalExtractedBytes: $totalBytes,
        );
    }

    /**
     * Validate an archive entry path fail-closed against traversal, absolute paths, and control bytes.
     *
     * @throws ReleaseArchiveRejected
     */
    private function validateEntryPath(string $rawName, bool $isDirectory): string
    {
        if ($rawName === '' || preg_match('/[\x00-\x1F\x7F]/', $rawName) === 1) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_PATH_TRAVERSAL,
                'archive entry name is empty or contains control characters',
            );
        }

        if (str_contains($rawName, '\\')) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_PATH_TRAVERSAL,
                sprintf('archive entry "%s" contains disallowed backslash separator', $rawName),
            );
        }

        if (str_starts_with($rawName, '/') || preg_match('/^[A-Za-z]:/', $rawName) === 1) {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_PATH_TRAVERSAL,
                sprintf('archive entry "%s" uses an absolute path', $rawName),
            );
        }

        $trimmed = $isDirectory ? rtrim($rawName, '/') : $rawName;
        if ($trimmed === '') {
            throw ReleaseArchiveRejected::because(
                ReleaseArchiveRejected::REASON_PATH_TRAVERSAL,
                'archive directory entry resolves to empty path',
            );
        }

        $segments = explode('/', $trimmed);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw ReleaseArchiveRejected::because(
                    ReleaseArchiveRejected::REASON_PATH_TRAVERSAL,
                    sprintf('archive entry "%s" contains traversal or dot segment', $rawName),
                );
            }
        }

        return implode('/', $segments);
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
