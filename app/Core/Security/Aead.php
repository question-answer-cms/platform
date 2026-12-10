<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The authenticated-encryption primitive, isolated from the envelope format.
 *
 * Separating the two is what lets the envelope, key-ID and rotation logic be tested against a
 * deterministic authenticated construction on a machine without `ext-sodium`, while the sodium
 * binding itself stays three function calls that CI exercises where the extension exists.
 *
 * Implementations must return exactly the ciphertext plus authentication tag, and must treat the
 * associated data as authenticated but not encrypted.
 */
interface Aead
{
    /** @return int<1, max> */
    public function nonceLength(): int;

    /** @return int<1, max> */
    public function keyLength(): int;

    /**
     * @throws \RuntimeException When the primitive fails.
     */
    public function seal(string $plaintext, string $associatedData, string $nonce, string $key): string;

    /**
     * @throws DecryptionFailed When authentication fails; implementations must not distinguish
     *                          between a wrong key, tampered bytes and mismatched associated data.
     */
    public function open(string $ciphertext, string $associatedData, string $nonce, string $key): string;
}
