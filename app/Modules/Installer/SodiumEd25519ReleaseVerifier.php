<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Production Ed25519 detached signature verifier backed by ext-sodium (UPD-001, SEC-G-01).
 */
final class SodiumEd25519ReleaseVerifier implements Ed25519ReleaseVerifier
{
    public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool
    {
        if (!extension_loaded('sodium')) {
            return false;
        }

        if (strlen($signatureBytes) !== 64 || strlen($publicKeyBytes) !== 32) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signatureBytes, $message, $publicKeyBytes);
    }
}
