<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Detached Ed25519 signature verifier contract for extension archives (EXT-006).
 */
interface Ed25519SignatureVerifier
{
    public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool;
}
