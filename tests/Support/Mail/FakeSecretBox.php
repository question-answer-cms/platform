<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Mail;

use QuestionAnswer\Contracts\Security\SecretBox;

/**
 * A reversible, AAD-bound stand-in for SecretBox.
 *
 * The real implementation needs ext-sodium and real key material; the mail queue's job is to bind a
 * payload to a message ID and to fail closed when the binding is wrong, and that behaviour is what
 * these tests exercise. The transform is a Caesar-free XOR with the AAD, which is not encryption and
 * says so.
 */
final class FakeSecretBox implements SecretBox
{
    public function encrypt(string $plaintext, string $associatedData): string
    {
        $key = hash('sha256', $associatedData, true);
        $stream = '';
        $block = 0;

        while (strlen($stream) < strlen($plaintext)) {
            $stream .= hash('sha256', $key . pack('N', $block), true);
            $block++;
        }

        return base64_encode(substr($plaintext ^ $stream, 0, strlen($plaintext)) . "\0" . $associatedData);
    }

    public function decrypt(string $envelope, string $associatedData): string
    {
        $raw = base64_decode($envelope, true);

        if ($raw === false) {
            throw new \RuntimeException('The ciphertext could not be decoded.');
        }

        $separator = strrpos($raw, "\0");

        if ($separator === false || substr($raw, $separator + 1) !== $associatedData) {
            throw new \RuntimeException('The ciphertext was sealed for a different context.');
        }

        $ciphertext = substr($raw, 0, $separator);
        $key = hash('sha256', $associatedData, true);
        $stream = '';
        $block = 0;

        while (strlen($stream) < strlen($ciphertext)) {
            $stream .= hash('sha256', $key . pack('N', $block), true);
            $block++;
        }

        return substr($ciphertext, 0, strlen($ciphertext)) ^ substr($stream, 0, strlen($ciphertext));
    }

    public function needsReencrypt(string $envelope): bool
    {
        return false;
    }
}
