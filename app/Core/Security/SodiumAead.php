<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * XChaCha20-Poly1305 (IETF) through `ext-sodium`.
 *
 * XChaCha20 is chosen over the IETF ChaCha20 variant for its 24-byte nonce: random nonces can be
 * generated per message without a counter to keep, which is the difference between a safe API and
 * one that is misused the moment two servers share a key.
 *
 * The extension is required by `composer.json`, so a missing extension is a broken installation
 * rather than a fallback case — and it fails loudly here instead of silently producing weaker
 * ciphertext.
 */
final class SodiumAead implements Aead
{
    public function __construct()
    {
        if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            throw new RuntimeException(
                'ext-sodium is required for secret encryption: install or enable it, then retry.'
            );
        }
    }

    public function nonceLength(): int
    {
        return (int) SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    }

    public function keyLength(): int
    {
        return (int) SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
    }

    public function seal(string $plaintext, string $associatedData, string $nonce, string $key): string
    {
        // The stub types this as string: an invalid key or nonce raises SodiumException rather than
        // returning false, and that exception propagates as a failure rather than a silent empty
        // ciphertext.
        return sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $associatedData, $nonce, $key);
    }

    public function open(string $ciphertext, string $associatedData, string $nonce, string $key): string
    {
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $associatedData, $nonce, $key);

        if ($plaintext === false) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        return $plaintext;
    }
}
