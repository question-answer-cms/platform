<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Security\SecretBox;
use RuntimeException;

/**
 * AEAD envelopes with a version, a key ID and mandatory associated data.
 *
 * **Envelope format:** `v1.<keyId>.<base64url(nonce || ciphertext)>`. It is ASCII-safe, so it
 * survives a database column, a JSON field and a `.env` line unchanged, and the version prefix
 * leaves room to change the shape later without guessing what an old string meant.
 *
 * **The key ID is inside the authenticated envelope and also selects the key.** Rotation therefore
 * needs no downtime: a new key becomes active, `encrypt()` starts using it, and `decrypt()` still
 * opens envelopes that name an older key until that key is retired. `needsReencrypt()` tells the
 * caller which rows to rewrite.
 *
 * **Associated data is mandatory** and is never empty: it binds a ciphertext to its purpose and row
 * (`totp:42`, `smtp:default`), so an attacker who can copy a ciphertext into another row cannot
 * make it decrypt there. Empty AAD is refused at call time rather than silently accepted as "no
 * binding".
 *
 * Failures are uniform. A wrong key, tampered bytes, a truncated envelope, an unknown key ID and
 * mismatched AAD all raise `DecryptionFailed` with the same message, because distinguishing them
 * tells an attacker which part to adjust next.
 */
final class VersionedSecretBox implements SecretBox
{
    private const PREFIX = 'v1';

    /**
     * @var array<int, string> Key ID to raw key bytes.
     */
    private array $keys = [];

    /**
     * @param array<int, string> $keys       Key ID to raw key bytes (see Aead::keyLength()).
     * @param int                $activeKeyId Key used for new encryptions; must exist in $keys.
     *
     * @throws InvalidArgumentException When a key is the wrong length, IDs collide or the active
     *                                  key is missing.
     */
    public function __construct(
        private readonly Aead $aead,
        array $keys,
        private readonly int $activeKeyId,
    ) {
        if ($keys === []) {
            throw new InvalidArgumentException('At least one encryption key is required.');
        }

        foreach ($keys as $id => $key) {
            if ($id < 0 || $id > 65535) {
                throw new InvalidArgumentException('A key ID must be between 0 and 65535.');
            }

            if (strlen($key) !== $this->aead->keyLength()) {
                throw new InvalidArgumentException(sprintf(
                    'Key %d must be exactly %d bytes.',
                    $id,
                    $this->aead->keyLength()
                ));
            }

            $this->keys[$id] = $key;
        }

        if (!array_key_exists($this->activeKeyId, $this->keys)) {
            throw new InvalidArgumentException('The active key ID is not among the configured keys.');
        }
    }

    public function encrypt(string $plaintext, string $associatedData): string
    {
        if ($plaintext === '') {
            throw new InvalidArgumentException('Refusing to encrypt an empty secret.');
        }

        if ($associatedData === '') {
            throw new InvalidArgumentException(
                'Associated data is required: an unbound ciphertext can be replayed into another row.'
            );
        }

        $nonce = random_bytes($this->aead->nonceLength());
        $ciphertext = $this->aead->seal($plaintext, $associatedData, $nonce, $this->keys[$this->activeKeyId]);

        return implode('.', [
            self::PREFIX,
            (string) $this->activeKeyId,
            self::base64UrlEncode($nonce . $ciphertext),
        ]);
    }

    public function decrypt(string $envelope, string $associatedData): string
    {
        if ($associatedData === '') {
            throw new InvalidArgumentException(
                'Associated data is required: an unbound ciphertext can be replayed into another row.'
            );
        }

        [$keyId, $nonce, $ciphertext] = $this->parse($envelope);

        $key = $this->keys[$keyId] ?? null;

        if ($key === null) {
            // Unknown key ID: a rotation that lost a key, or a forged envelope. Either way, refuse.
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        return $this->aead->open($ciphertext, $associatedData, $nonce, $key);
    }

    public function needsReencrypt(string $envelope): bool
    {
        try {
            [$keyId] = $this->parse($envelope);
        } catch (RuntimeException) {
            // An envelope this implementation cannot read is not usable as-is, so it "needs"
            // rewriting — the caller's decrypt() will then report the real failure.
            return true;
        }

        return $keyId !== $this->activeKeyId;
    }

    /**
     * Add a key, optionally making it the active one. Existing envelopes stay readable.
     */
    public function withKey(int $keyId, string $key, bool $makeActive = true): self
    {
        $keys = $this->keys;
        $keys[$keyId] = $key;

        return new self($this->aead, $keys, $makeActive ? $keyId : $this->activeKeyId);
    }

    /**
     * Re-encrypt an envelope under the active key, keeping the same associated data.
     */
    public function reencrypt(string $envelope, string $associatedData): string
    {
        return $this->encrypt($this->decrypt($envelope, $associatedData), $associatedData);
    }

    /**
     * @return list<int>
     */
    public function keyIds(): array
    {
        $ids = array_keys($this->keys);
        sort($ids);

        return $ids;
    }

    public function activeKeyId(): int
    {
        return $this->activeKeyId;
    }

    /**
     * @return array{int, string, string} Key ID, nonce and ciphertext.
     *
     * @throws DecryptionFailed When the envelope is not one of ours or is truncated.
     */
    private function parse(string $envelope): array
    {
        $parts = explode('.', $envelope);

        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        if (!ctype_digit($parts[1])) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        $raw = self::base64UrlDecode($parts[2]);

        if ($raw === null) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        $nonceLength = $this->aead->nonceLength();

        if (strlen($raw) <= $nonceLength) {
            throw DecryptionFailed::becauseAuthenticationFailed();
        }

        return [(int) $parts[1], substr($raw, 0, $nonceLength), substr($raw, $nonceLength)];
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $encoded) !== 1) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/');

        $remainder = strlen($padded) % 4;
        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
