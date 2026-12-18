<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable result of staging a verified release archive into an isolated directory (UPD-002).
 */
final readonly class StagedRelease
{
    /**
     * @param list<string> $extractedFiles Sorted relative paths extracted inside $stagingDir.
     */
    public function __construct(
        public ReleaseMetadata $metadata,
        public string $stagingDir,
        public array $extractedFiles,
        public int $totalExtractedBytes,
    ) {
    }
}
