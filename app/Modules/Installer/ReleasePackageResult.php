<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable summary of a built, checksummed, and signed production release ZIP (INS-006).
 */
final readonly class ReleasePackageResult
{
    /**
     * @param list<string> $includedFiles
     * @param list<string> $excludedPaths
     */
    public function __construct(
        public string $version,
        public string $zipPath,
        public string $checksumPath,
        public string $metadataPath,
        public string $sha256,
        public int $sizeBytes,
        public string $signatureHex,
        public string $signedMetadataJson,
        public array $includedFiles,
        public array $excludedPaths,
    ) {
    }
}
