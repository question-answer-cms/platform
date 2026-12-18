<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Immutable pinned Ed25519 release signing public key with optional rotation window (UPD-001, SEC-G-01).
 */
final readonly class TrustedReleaseKey
{
    private const KEY_ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/';
    private const HEX_32_BYTES_PATTERN = '/^[0-9a-f]{64}$/i';

    public function __construct(
        public string $keyId,
        public string $publicKeyHex,
        public int $notBefore = 0,
        public ?int $notAfter = null,
        public bool $revoked = false,
    ) {
        if (preg_match(self::KEY_ID_PATTERN, $this->keyId) !== 1) {
            throw new InvalidArgumentException('Invalid trusted release key ID.');
        }

        if (preg_match(self::HEX_32_BYTES_PATTERN, $this->publicKeyHex) !== 1) {
            throw new InvalidArgumentException('Ed25519 public key must be 64 hexadecimal characters (32 bytes).');
        }

        if ($this->notAfter !== null && $this->notAfter < $this->notBefore) {
            throw new InvalidArgumentException('Key notAfter timestamp cannot precede notBefore.');
        }
    }

    public function isActiveAt(int $now): bool
    {
        if ($this->revoked) {
            return false;
        }

        if ($now < $this->notBefore) {
            return false;
        }

        if ($this->notAfter !== null && $now > $this->notAfter) {
            return false;
        }

        return true;
    }

    public function publicKeyBytes(): string
    {
        $bytes = hex2bin($this->publicKeyHex);
        if ($bytes === false || strlen($bytes) !== 32) {
            throw new InvalidArgumentException('Invalid Ed25519 public key hex encoding.');
        }

        return $bytes;
    }

    public function withNotAfter(int $notAfter): self
    {
        return new self(
            keyId: $this->keyId,
            publicKeyHex: $this->publicKeyHex,
            notBefore: $this->notBefore,
            notAfter: $notAfter,
            revoked: $this->revoked,
        );
    }

    public function asRevoked(): self
    {
        return new self(
            keyId: $this->keyId,
            publicKeyHex: $this->publicKeyHex,
            notBefore: $this->notBefore,
            notAfter: $this->notAfter,
            revoked: true,
        );
    }
}
