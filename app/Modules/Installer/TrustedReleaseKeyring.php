<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Immutable pinned keyring of trusted Ed25519 release signing keys supporting
 * overlap-window key rotation and immediate revocation (UPD-001, SEC-G-01).
 */
final class TrustedReleaseKeyring
{
    /** @var array<string, TrustedReleaseKey> */
    private readonly array $keys;

    /**
     * @param list<TrustedReleaseKey> $keys
     */
    public function __construct(array $keys)
    {
        $indexed = [];
        foreach ($keys as $key) {
            if (isset($indexed[$key->keyId])) {
                throw new InvalidArgumentException(sprintf('Duplicate release key ID "%s".', $key->keyId));
            }
            $indexed[$key->keyId] = $key;
        }

        $this->keys = $indexed;
    }

    /**
     * Rotate to a new release signing key, optionally retiring an outgoing key after a grace period.
     */
    public function rotate(
        TrustedReleaseKey $newKey,
        ?string $retireKeyId = null,
        ?int $graceUntil = null,
    ): self {
        $next = $this->keys;
        if (isset($next[$newKey->keyId])) {
            throw new InvalidArgumentException(sprintf('Key ID "%s" already exists in keyring.', $newKey->keyId));
        }

        $next[$newKey->keyId] = $newKey;

        if ($retireKeyId !== null && isset($next[$retireKeyId])) {
            $next[$retireKeyId] = $graceUntil !== null
                ? $next[$retireKeyId]->withNotAfter($graceUntil)
                : $next[$retireKeyId]->asRevoked();
        }

        return new self(array_values($next));
    }

    /**
     * Immediately revoke a pinned key ID so future signatures from it fail closed.
     */
    public function revoke(string $keyId): self
    {
        if (!isset($this->keys[$keyId])) {
            throw new InvalidArgumentException(sprintf('Unknown key ID "%s".', $keyId));
        }

        $next = $this->keys;
        $next[$keyId] = $next[$keyId]->asRevoked();

        return new self(array_values($next));
    }

    /**
     * Resolve an active pinned key at timestamp $now, or fail closed.
     *
     * @throws ReleaseMetadataRejected
     */
    public function resolveActive(string $keyId, int $now): TrustedReleaseKey
    {
        if (!isset($this->keys[$keyId])) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_UNKNOWN_KEY,
                sprintf('release signing key "%s" is not in the pinned keyring', $keyId),
            );
        }

        $key = $this->keys[$keyId];
        if (!$key->isActiveAt($now)) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_REVOKED_KEY,
                sprintf('release signing key "%s" is revoked or outside its validity window', $keyId),
            );
        }

        return $key;
    }

    /**
     * @return list<TrustedReleaseKey>
     */
    public function all(): array
    {
        return array_values($this->keys);
    }
}
