<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use ZipArchive;

/**
 * Verifies detached Ed25519 signatures and safely extracts extension ZIP archives (EXT-006).
 *
 * Security invariants (SEC-F-01, SEC-G-01, SEC-G-03, SEC-G-05):
 * - Requires an authenticated administrator with valid step-up sudo.
 * - Verifies detached Ed25519 signature against a pinned trusted public key BEFORE opening
 *   the archive; unsigned packages are refused unless an explicit, audited admin override is set.
 * - Pre-scans every archive entry before writing any byte to disk: refuses traversal (`..`),
 *   absolute paths, Windows drive prefixes, null bytes, Unix symlinks, and zip-bomb limits.
 */
final class ExtensionPackageInstaller
{
    public const MAX_ENTRIES = 500;
    public const MAX_TOTAL_BYTES = 20_971_520; // 20 MB

    private readonly Ed25519SignatureVerifier $verifier;

    /**
     * @param array<string, string> $trustedPublicKeys Map of keyId => base64-encoded Ed25519 public key.
     */
    public function __construct(
        private readonly array $trustedPublicKeys,
        private readonly AuditLogger $audit,
        ?Ed25519SignatureVerifier $verifier = null,
    ) {
        $this->verifier = $verifier ?? new SodiumEd25519Verifier();
    }

    /**
     * Verify signature and safely extract a ZIP extension package into $targetDir.
     *
     * @return array{entries: list<string>, signatureState: string, keyId: string|null}
     *
     * @throws PackageRejected
     */
    public function verifyAndExtract(
        Actor $actor,
        string $archivePath,
        string $targetDir,
        ?string $detachedSignatureBase64,
        ?string $keyId,
        int $now,
        bool $allowUnsignedOverride = false,
    ): array {
        $archiveLabel = basename($archivePath);

        if (!$actor->isAuthenticated() || !$actor->hasRole('admin') || !$actor->hasValidSudo($now)) {
            $this->audit->record('extension.package_install', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                'reason' => PackageRejected::REASON_ADMIN_STEP_UP_REQUIRED,
            ]);

            throw PackageRejected::because(
                PackageRejected::REASON_ADMIN_STEP_UP_REQUIRED,
                'package installation requires an authenticated administrator with recent step-up verification'
            );
        }

        if (!is_file($archivePath)) {
            throw PackageRejected::because(
                PackageRejected::REASON_MISSING_ARCHIVE,
                sprintf('archive "%s" does not exist', $archiveLabel)
            );
        }

        $archiveBytes = file_get_contents($archivePath);
        if (!is_string($archiveBytes) || $archiveBytes === '') {
            throw PackageRejected::because(
                PackageRejected::REASON_INVALID_ARCHIVE,
                sprintf('archive "%s" could not be read or is empty', $archiveLabel)
            );
        }

        $signatureState = $this->verifySignature(
            $actor,
            $archiveLabel,
            $archiveBytes,
            $detachedSignatureBase64,
            $keyId,
            $allowUnsignedOverride
        );

        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw PackageRejected::because(
                PackageRejected::REASON_INVALID_ARCHIVE,
                sprintf('archive "%s" is not a valid ZIP file', $archiveLabel)
            );
        }

        try {
            $safeEntries = $this->preScanZip($zip, $actor, $archiveLabel);
            $extracted = $this->extractSafeEntries($zip, $safeEntries, $targetDir);
        } finally {
            $zip->close();
        }

        $this->audit->record('extension.package_extract', $actor->userId, 'extension_package', $archiveLabel, 'success', [
            'signature_state' => $signatureState,
            'key_id' => $keyId,
            'entry_count' => count($extracted),
        ]);

        return [
            'entries' => $extracted,
            'signatureState' => $signatureState,
            'keyId' => $signatureState === 'verified' ? $keyId : null,
        ];
    }

    /**
     * @throws PackageRejected
     */
    private function verifySignature(
        Actor $actor,
        string $archiveLabel,
        string $archiveBytes,
        ?string $detachedSignatureBase64,
        ?string $keyId,
        bool $allowUnsignedOverride,
    ): string {
        if ($detachedSignatureBase64 === null || trim($detachedSignatureBase64) === '') {
            if (!$allowUnsignedOverride) {
                $this->audit->record('extension.package_verify', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                    'reason' => PackageRejected::REASON_MISSING_SIGNATURE,
                ]);

                throw PackageRejected::because(
                    PackageRejected::REASON_MISSING_SIGNATURE,
                    'detached Ed25519 signature is required unless an explicit administrator override is granted'
                );
            }

            $this->audit->record('extension.package_unsigned_override', $actor->userId, 'extension_package', $archiveLabel, 'success', [
                'signature_state' => 'unsigned_override',
            ]);

            return 'unsigned_override';
        }

        if ($keyId === null || !isset($this->trustedPublicKeys[$keyId])) {
            $this->audit->record('extension.package_verify', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                'reason' => PackageRejected::REASON_UNTRUSTED_KEY,
                'key_id' => $keyId,
            ]);

            throw PackageRejected::because(
                PackageRejected::REASON_UNTRUSTED_KEY,
                sprintf('signing key "%s" is not in the trusted keyring', (string) $keyId)
            );
        }

        $sigBytes = base64_decode($detachedSignatureBase64, true);
        $pubKeyBytes = base64_decode($this->trustedPublicKeys[$keyId], true);

        if (
            !is_string($sigBytes)
            || !is_string($pubKeyBytes)
            || !$this->verifier->verify($archiveBytes, $sigBytes, $pubKeyBytes)
        ) {
            $this->audit->record('extension.package_verify', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                'reason' => PackageRejected::REASON_INVALID_SIGNATURE,
                'key_id' => $keyId,
            ]);

            throw PackageRejected::because(
                PackageRejected::REASON_INVALID_SIGNATURE,
                sprintf('detached Ed25519 signature verification failed for key "%s"', $keyId)
            );
        }

        return 'verified';
    }

    /**
     * Pre-scan every archive entry before writing anything to disk (SEC-G-03).
     *
     * @return list<array{index: int, normalized: string, isDir: bool}>
     *
     * @throws PackageRejected
     */
    private function preScanZip(ZipArchive $zip, Actor $actor, string $archiveLabel): array
    {
        $count = $zip->numFiles;
        if ($count > self::MAX_ENTRIES) {
            throw PackageRejected::because(
                PackageRejected::REASON_ARCHIVE_LIMIT_EXCEEDED,
                sprintf('archive exceeds maximum of %d entries', self::MAX_ENTRIES)
            );
        }

        $totalBytes = 0;
        $safe = [];

        for ($i = 0; $i < $count; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                throw PackageRejected::because(
                    PackageRejected::REASON_INVALID_ARCHIVE,
                    sprintf('unable to read entry #%d metadata', $i)
                );
            }

            $rawName = (string) $stat['name'];

            // Refuse Unix symlinks (mode 0120000 in upper 16 bits of external attributes).
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                $fileType = ($attr >> 16) & 0170000;
                if ($fileType === 0120000) {
                    $this->audit->record('extension.package_extract', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                        'reason' => PackageRejected::REASON_TRAVERSAL_ENTRY,
                    ]);

                    throw PackageRejected::because(
                        PackageRejected::REASON_TRAVERSAL_ENTRY,
                        sprintf('symlink entry "%s" is forbidden', $rawName)
                    );
                }
            }

            $normalized = $this->assertSafeEntryPath($rawName, $actor, $archiveLabel);
            $size = (int) $stat['size'];
            $totalBytes += $size;

            if ($size < 0 || $totalBytes > self::MAX_TOTAL_BYTES) {
                throw PackageRejected::because(
                    PackageRejected::REASON_ARCHIVE_LIMIT_EXCEEDED,
                    sprintf('archive uncompressed size exceeds %d bytes', self::MAX_TOTAL_BYTES)
                );
            }

            $safe[] = [
                'index' => $i,
                'normalized' => $normalized,
                'isDir' => str_ends_with($normalized, '/'),
            ];
        }

        return $safe;
    }

    /**
     * @throws PackageRejected
     */
    private function assertSafeEntryPath(string $rawName, Actor $actor, string $archiveLabel): string
    {
        if (
            $rawName === ''
            || str_contains($rawName, "\0")
            || str_starts_with($rawName, '/')
            || str_starts_with($rawName, '\\')
            || preg_match('/^[A-Za-z]:/', $rawName) === 1
        ) {
            $this->audit->record('extension.package_extract', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                'reason' => PackageRejected::REASON_TRAVERSAL_ENTRY,
            ]);

            throw PackageRejected::because(
                PackageRejected::REASON_TRAVERSAL_ENTRY,
                sprintf('unsafe archive entry path "%s"', $rawName)
            );
        }

        $normalized = str_replace('\\', '/', $rawName);
        foreach (explode('/', rtrim($normalized, '/')) as $segment) {
            if ($segment === '..' || $segment === '.') {
                $this->audit->record('extension.package_extract', $actor->userId, 'extension_package', $archiveLabel, 'denied', [
                    'reason' => PackageRejected::REASON_TRAVERSAL_ENTRY,
                ]);

                throw PackageRejected::because(
                    PackageRejected::REASON_TRAVERSAL_ENTRY,
                    sprintf('path traversal segment in archive entry "%s"', $rawName)
                );
            }
        }

        return $normalized;
    }

    /**
     * @param list<array{index: int, normalized: string, isDir: bool}> $entries
     *
     * @return list<string>
     *
     * @throws PackageRejected
     */
    private function extractSafeEntries(ZipArchive $zip, array $entries, string $targetDir): array
    {
        if (!is_dir($targetDir) && !mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
            throw PackageRejected::because(
                PackageRejected::REASON_INVALID_ARCHIVE,
                'unable to create extraction target directory'
            );
        }

        $realRoot = realpath($targetDir);
        if ($realRoot === false) {
            throw PackageRejected::because(
                PackageRejected::REASON_INVALID_ARCHIVE,
                'unable to resolve extraction target directory'
            );
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $realRoot), '/') . '/';
        $written = [];

        foreach ($entries as $entry) {
            $relative = $entry['normalized'];
            $dest = $realRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, rtrim($relative, '/'));

            if ($entry['isDir']) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0700, true);
                }
                continue;
            }

            $parentDir = dirname($dest);
            if (!is_dir($parentDir)) {
                mkdir($parentDir, 0700, true);
            }

            $realParent = realpath($parentDir);
            $normalizedParent = $realParent === false ? '' : rtrim(str_replace('\\', '/', $realParent), '/') . '/';
            if ($realParent === false || !str_starts_with($normalizedParent, $normalizedRoot)) {
                throw PackageRejected::because(
                    PackageRejected::REASON_TRAVERSAL_ENTRY,
                    sprintf('entry "%s" escapes target directory', $relative)
                );
            }

            $contents = $zip->getFromIndex($entry['index']);
            if (!is_string($contents)) {
                throw PackageRejected::because(
                    PackageRejected::REASON_INVALID_ARCHIVE,
                    sprintf('unable to read entry "%s" contents', $relative)
                );
            }

            file_put_contents($dest, $contents, LOCK_EX);
            $written[] = $relative;
        }

        return $written;
    }
}
