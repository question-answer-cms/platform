<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Security;

use QuestionAnswer\Core\Security\Aead;
use QuestionAnswer\Core\Security\DecryptionFailed;

/**
 * A deterministic authenticated construction for testing the envelope and rotation logic.
 *
 * This is **not** a cryptographic primitive and must never be used to protect anything: it is
 * HMAC-SHA256 with a keystream derived from the same HMAC, which authenticates and hides but offers
 * no claim beyond "the tests exercise the right branches". Its purpose is to let the versioning,
 * key-ID, AAD-binding and rotation behaviour be verified on a machine without `ext-sodium`, while
 * `SodiumAead` is exercised where the extension exists.
 */
final class HmacAead implements Aead
{
    public function nonceLength(): int
    {
        return 24;
    }

    public function keyLength(): int
    {
        return 32;
    }

    public function seal(string $plaintext, string $associatedData, string $nonce, string $key): string
    {
        $ciphertext = $this->xorStream($plaintext, $nonce, $key);
        $tag = substr(hash_hmac('sha256', $associatedData . "\0" . $nonce . "\0" . $ciphertext, $key, true), 0, 16);

        return $ciphertext . $tag;
    }

    public function open(string $ciphertext, string $associatedData, string $nonce, string $key): string
    {
        if (strlen($ciphertext) <= 16) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        $body = substr($ciphertext, 0, -16);
        $tag = substr($ciphertext, -16);
        $expected = substr(hash_hmac('sha256', $associatedData . "\0" . $nonce . "\0" . $body, $key, true), 0, 16);

        if (!hash_equals($expected, $tag)) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        return $this->xorStream($body, $nonce, $key);
    }

    private function xorStream(string $input, string $nonce, string $key): string
    {
        $stream = '';
        $block = 0;
        $length = strlen($input);

        while (strlen($stream) < $length) {
            $stream .= hash_hmac('sha256', $nonce . ':' . $block, $key, true);
            $block++;
        }

        return $input ^ substr($stream, 0, $length);
    }
}
