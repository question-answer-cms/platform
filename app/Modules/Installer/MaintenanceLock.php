<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use JsonException;

/**
 * Exclusive file-backed maintenance lock ensuring only one update runs at a time (UPD-004).
 */
final class MaintenanceLock
{
    public const DEFAULT_TTL_SECONDS = 1800;

    public function __construct(
        private readonly string $lockFilePath,
    ) {
    }

    /**
     * Atomically acquire the exclusive maintenance lock (reclaiming only if stale past expiresAt).
     *
     * @throws UpdateLockException When another active update holds the lock.
     */
    public function acquire(
        string $updateId,
        int $now,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        string $reason = 'update',
    ): string {
        $dir = dirname($this->lockFilePath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to create lock directory');
        }

        $existing = $this->readRaw();
        if ($existing !== null) {
            $expiresAt = is_int($existing['expiresAt'] ?? null) ? $existing['expiresAt'] : 0;
            if ($now < $expiresAt) {
                throw UpdateLockException::because(
                    UpdateLockException::REASON_ALREADY_LOCKED,
                    sprintf('maintenance lock is already held by update "%s"', is_string($existing['updateId'] ?? null) ? $existing['updateId'] : 'unknown'),
                );
            }

            @unlink($this->lockFilePath);
        }

        $token = bin2hex(random_bytes(24));
        $payload = json_encode([
            'updateId' => $updateId,
            'lockToken' => $token,
            'acquiredAt' => $now,
            'expiresAt' => $now + max(60, $ttlSeconds),
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR);

        $handle = @fopen($this->lockFilePath, 'xb');
        if ($handle === false) {
            throw UpdateLockException::because(
                UpdateLockException::REASON_ALREADY_LOCKED,
                'concurrent process acquired the maintenance lock',
            );
        }

        try {
            if (fwrite($handle, $payload) === false) {
                throw UpdateLockException::because(UpdateLockException::REASON_IO_ERROR, 'unable to write lock payload');
            }
        } finally {
            fclose($handle);
        }

        @chmod($this->lockFilePath, 0600);

        return $token;
    }

    public function isActive(int $now): bool
    {
        $existing = $this->readRaw();
        if ($existing === null) {
            return false;
        }

        $expiresAt = is_int($existing['expiresAt'] ?? null) ? $existing['expiresAt'] : 0;

        return $now < $expiresAt;
    }

    /**
     * Return public maintenance metadata (never exposing lockToken).
     *
     * @return array{updateId: string, acquiredAt: int, expiresAt: int, reason: string}|null
     */
    public function status(): ?array
    {
        $existing = $this->readRaw();
        if ($existing === null) {
            return null;
        }

        return [
            'updateId' => is_string($existing['updateId'] ?? null) ? $existing['updateId'] : '',
            'acquiredAt' => is_int($existing['acquiredAt'] ?? null) ? $existing['acquiredAt'] : 0,
            'expiresAt' => is_int($existing['expiresAt'] ?? null) ? $existing['expiresAt'] : 0,
            'reason' => is_string($existing['reason'] ?? null) ? $existing['reason'] : 'update',
        ];
    }

    /**
     * @throws UpdateLockException
     */
    public function assertHeldBy(string $lockToken, int $now): void
    {
        $existing = $this->readRaw();
        if ($existing === null) {
            throw UpdateLockException::because(UpdateLockException::REASON_INVALID_TOKEN, 'maintenance lock is not held');
        }

        $storedToken = is_string($existing['lockToken'] ?? null) ? $existing['lockToken'] : '';
        $expiresAt = is_int($existing['expiresAt'] ?? null) ? $existing['expiresAt'] : 0;

        if ($storedToken === '' || !hash_equals($storedToken, $lockToken) || $now >= $expiresAt) {
            throw UpdateLockException::because(UpdateLockException::REASON_INVALID_TOKEN, 'invalid or expired maintenance lock token');
        }
    }

    /**
     * @throws UpdateLockException
     */
    public function release(string $lockToken): void
    {
        $existing = $this->readRaw();
        if ($existing === null) {
            return;
        }

        $storedToken = is_string($existing['lockToken'] ?? null) ? $existing['lockToken'] : '';
        if ($storedToken === '' || !hash_equals($storedToken, $lockToken)) {
            throw UpdateLockException::because(UpdateLockException::REASON_INVALID_TOKEN, 'cannot release maintenance lock with mismatched token');
        }

        @unlink($this->lockFilePath);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readRaw(): ?array
    {
        if (!is_file($this->lockFilePath)) {
            return null;
        }

        $raw = @file_get_contents($this->lockFilePath);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
