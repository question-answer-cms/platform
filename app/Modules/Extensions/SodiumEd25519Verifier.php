<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * libsodium-backed detached Ed25519 signature verifier (EXT-006 / SEC-G-01).
 *
 * Fails closed when ext-sodium is unavailable or key/signature lengths are invalid.
 */
final class SodiumEd25519Verifier implements Ed25519SignatureVerifier
{
    public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }

        if (strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        if (strlen($publicKeyBytes) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signatureBytes, $message, $publicKeyBytes);
    }
}
