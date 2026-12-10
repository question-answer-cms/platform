<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * Authentication failed: wrong key, tampered ciphertext, or mismatched associated data.
 *
 * One exception for all three, with one message, because distinguishing them tells an attacker
 * which of the three they got wrong — and the caller's only correct response is the same in every
 * case: refuse. The message never carries plaintext, a key, or the envelope.
 */
final class DecryptionFailed extends RuntimeException
{
    public static function becauseAuthenticationFailed(): self
    {
        return new self('The ciphertext could not be authenticated.');
    }
}
