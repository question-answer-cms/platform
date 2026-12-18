<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable summary returned when database and first-admin installation completes (INS-003).
 */
final readonly class InstallResult
{
    public function __construct(
        public string $adminUserId,
        public bool $mfaEnrollmentPromptRequired,
        public string $configFilePath,
        public int $migrationsApplied,
        public bool $resumed,
    ) {
    }
}
