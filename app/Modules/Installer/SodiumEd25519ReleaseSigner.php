<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;
use RuntimeException;

/**
 * Production Ed25519 release metadata signer backed by ext-sodium (INS-006).
 */
final class SodiumEd25519ReleaseSigner implements Ed25519ReleaseSigner
{
    private readonly string $secretKey;

    public function __construct(string $secretKeyBytes)
    {
        if (strlen($secretKeyBytes) !== 64) {
            throw new InvalidArgumentException('Ed25519 secret key must be exactly 64 raw bytes.');
        }

        $this->secretKey = $secretKeyBytes;
    }

    public function sign(string $payload): string
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new RuntimeException('ext-sodium is required for Ed25519 release signing.');
        }

        return sodium_crypto_sign_detached($payload, $this->secretKey);
    }
}
