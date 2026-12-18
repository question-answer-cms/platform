<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * Builds deterministic production release ZIPs with SHA-256 checksums, detached Ed25519
 * signatures, and signed release metadata envelopes compatible with UPD-001 (INS-006).
 */
final class ReleaseZipBuilder
{
    /**
     * Build a production release ZIP from $sourceDir into $outputDir, omitting all dev/test/tool files.
     *
     * @param string $sourceDir      Prepared production tree containing compiled artifacts and classmap autoloader.
     * @param string $outputDir      Target directory for the ZIP, .sha256, .sig, and .metadata.json artifacts.
     * @param string $version        SemVer release version (e.g. "0.5.0").
     * @param string $keyId          Trusted signing key ID matching TrustedReleaseKeyring.
     * @param string $secretKeyBytes Raw 64-byte Ed25519 secret key (sodium_crypto_sign_secretkey).
     * @param int    $expiresAt      UNIX timestamp after which signed metadata expires.
     */
    public function build(
        string $sourceDir,
        string $outputDir,
        string $version,
        string $keyId,
        string $secretKeyBytes,
        int $expiresAt,
        string $minCoreVersion = '0.5.0',
        string $minPhpVersion = '8.5.0',
        ?string $downloadUrl = null,
    ): ReleaseZipArtifact {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ext-zip is required to build release ZIP archives.');
        }

        if (!extension_loaded('sodium') || strlen($secretKeyBytes) !== 64) {
            throw new InvalidArgumentException('A 64-byte Ed25519 secret key and ext-sodium are required for release signing.');
        }

        if (!is_dir($sourceDir)) {
            throw new InvalidArgumentException('Release source directory does not exist.');
        }

        if (!is_dir($outputDir) && !mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Unable to create release output directory.');
        }

        $entries = $this->collectEligibleEntries($sourceDir);
        $violations = ReleaseZipPolicy::auditEntries(array_keys($entries));

        if ($violations !== []) {
            throw new InvalidArgumentException('Release tree failed policy audit: ' . implode(' ', $violations));
        }

        $baseName = sprintf('questionanswer-%s.zip', $version);
        $cleanOut = rtrim($outputDir, '/' . chr(92));
        $zipPath = $cleanOut . '/' . $baseName;

        $zip = new ZipArchive();
        $openResult = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($openResult !== true) {
            throw new RuntimeException(sprintf('Unable to open release ZIP "%s" for writing.', $zipPath));
        }

        foreach ($entries as $relative => $absolutePath) {
            if (!$zip->addFile($absolutePath, $relative)) {
                $zip->close();
                @unlink($zipPath);

                throw new RuntimeException(sprintf('Unable to add "%s" to release ZIP.', $relative));
            }
        }

        $zip->close();

        $zipBytes = file_get_contents($zipPath);

        if (!is_string($zipBytes)) {
            throw new RuntimeException('Unable to read generated release ZIP.');
        }

        $sha256 = hash('sha256', $zipBytes);
        $sizeBytes = strlen($zipBytes);

        $checksumPath = $zipPath . '.sha256';
        file_put_contents($checksumPath, sprintf("%s  %s\n", $sha256, $baseName));

        $sigBytes = sodium_crypto_sign_detached($zipBytes, $secretKeyBytes);
        $signaturePath = $zipPath . '.sig';
        file_put_contents($signaturePath, bin2hex($sigBytes) . "\n");

        $metadataPayload = json_encode(
            [
                'version' => $version,
                'minCoreVersion' => $minCoreVersion,
                'minPhpVersion' => $minPhpVersion,
                'sha256' => $sha256,
                'sizeBytes' => $sizeBytes,
                'expiresAt' => $expiresAt,
                'downloadUrl' => $downloadUrl ?? ('https://releases.questionanswer.example/' . $baseName),
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        $metadataSig = bin2hex(sodium_crypto_sign_detached($metadataPayload, $secretKeyBytes));
        $envelopeJson = json_encode(
            [
                'keyId' => $keyId,
                'signature' => $metadataSig,
                'payload' => $metadataPayload,
            ],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ) . "\n";

        $metadataEnvelopePath = $zipPath . '.metadata.json';
        file_put_contents($metadataEnvelopePath, $envelopeJson);

        return new ReleaseZipArtifact(
            version: $version,
            zipPath: $zipPath,
            checksumPath: $checksumPath,
            signaturePath: $signaturePath,
            metadataEnvelopePath: $metadataEnvelopePath,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            entryCount: count($entries),
        );
    }

    /**
     * Verify a release ZIP against its .sha256 checksum file and detached Ed25519 .sig file.
     *
     * @throws RuntimeException When checksum or Ed25519 signature verification fails.
     */
    public function verifyArtifact(
        ReleaseZipArtifact $artifact,
        string $publicKeyBytes,
        ?Ed25519ReleaseVerifier $verifier = null,
    ): void {
        $zipBytes = file_get_contents($artifact->zipPath);
        $checksumRaw = file_get_contents($artifact->checksumPath);
        $sigHexRaw = file_get_contents($artifact->signaturePath);

        if (!is_string($zipBytes) || !is_string($checksumRaw) || !is_string($sigHexRaw)) {
            throw new RuntimeException('Missing release ZIP, checksum, or signature artifact.');
        }

        $actualSha = hash('sha256', $zipBytes);
        $expectedSha = trim(explode(' ', trim($checksumRaw), 2)[0]);

        if (!hash_equals($expectedSha, $actualSha)) {
            throw new RuntimeException('Release ZIP SHA-256 checksum mismatch.');
        }

        $sigBytes = hex2bin(trim($sigHexRaw));

        if (!is_string($sigBytes)) {
            throw new RuntimeException('Malformed hex signature in release .sig file.');
        }

        $ed25519 = $verifier ?? new SodiumEd25519ReleaseVerifier();

        if (!$ed25519->verify($zipBytes, $sigBytes, $publicKeyBytes)) {
            throw new RuntimeException('Release ZIP Ed25519 detached signature verification failed.');
        }
    }

    /**
     * Collect all eligible production files sorted deterministically by relative path.
     *
     * @return array<string, string> Relative ZIP path => absolute source path.
     */
    private function collectEligibleEntries(string $sourceDir): array
    {
        $root = rtrim(str_replace(chr(92), '/', $sourceDir), '/');
        $prefixLen = strlen($root) + 1;
        $entries = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }

            $abs = str_replace(chr(92), '/', $file->getPathname());
            $rel = substr($abs, $prefixLen);

            if (ReleaseZipPolicy::isForbiddenPath($rel)) {
                continue;
            }

            $entries[$rel] = $file->getPathname();
        }

        ksort($entries, SORT_STRING);

        return $entries;
    }
}
