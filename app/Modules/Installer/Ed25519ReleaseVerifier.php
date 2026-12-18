<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Detached Ed25519 signature verification contract for release metadata (UPD-001, SEC-G-01).
 */
interface Ed25519ReleaseVerifier
{
    public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool;
}
