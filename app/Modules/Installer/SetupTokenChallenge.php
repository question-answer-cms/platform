<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Metadata for an issued one-time setup ownership token written to storage/ (INS-002).
 */
final readonly class SetupTokenChallenge
{
    public function __construct(
        public string $tokenFilePath,
        public int $issuedAt,
        public int $expiresAt,
    ) {
    }
}
