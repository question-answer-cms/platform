<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable verified release metadata produced after Ed25519 signature and expiry checks (UPD-001).
 */
final readonly class ReleaseMetadata
{
    public function __construct(
        public string $version,
        public string $minCoreVersion,
        public string $minPhpVersion,
        public string $sha256,
        public int $sizeBytes,
        public int $expiresAt,
        public string $downloadUrl,
        public string $keyId,
        public string $releaseNotes = '',
    ) {
    }
}
