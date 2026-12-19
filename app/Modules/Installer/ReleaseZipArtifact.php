<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable descriptor of a built and signed production release ZIP artifact (INS-006).
 */
final readonly class ReleaseZipArtifact
{
    public function __construct(
        public string $version,
        public string $zipPath,
        public string $checksumPath,
        public string $signaturePath,
        public string $metadataEnvelopePath,
        public string $sha256,
        public int $sizeBytes,
        public int $entryCount,
    ) {
    }
}
