<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;
use RuntimeException;

/**
 * File-ownership proof and exclusive session lock for the browser installer (INS-002).
 *
 * Writes a short-lived, one-time setup token into private storage/ so the site owner must
 * prove file access before setup begins. Once verified, the token is immediately invalidated
 * and removed, and an exclusive setup session locks out all other visitors.
 */
final class SetupOwnershipProof
{
    public const DEFAULT_TOKEN_TTL_SECONDS = 900;
    public const DEFAULT_SESSION_TTL_SECONDS = 1800;

    private const TOKEN_FILENAME = 'setup-token.txt';
    private const STATE_FILENAME = 'setup-state.json';
    private const LOCK_FILENAME = 'setup-state.lock';

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param string                $storageDir Private writable storage/ directory.
     * @param (callable(): int)|null $clock     Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly string $storageDir,
        ?callable $clock = null,
    ) {
        if (trim($this->storageDir) === '') {
            throw new InvalidArgumentException('Storage directory must not be empty.');
        }

        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Generate and write a one-time setup token to storage/setup-token.txt (chmod 0600).
     *
     * @throws SetupOwnershipDenied When an active setup session already holds the lock.
     */
    public function issueToken(int $ttlSeconds = self::DEFAULT_TOKEN_TTL_SECONDS): SetupTokenChallenge
    {
        if ($ttlSeconds <= 0 || $ttlSeconds > 3600) {
            throw new InvalidArgumentException('Setup token TTL must be between 1 and 3600 seconds.');
        }

        return $this->withLock(function () use ($ttlSeconds): SetupTokenChallenge {
            $now = ($this->clock)();
            $state = $this->readState();

            if ($this->hasActiveSession($state, $now)) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_SESSION_LOCKED,
                    423,
                    'An active setup session is already in progress.',
                );
            }

            $plainToken = bin2hex(random_bytes(24));
            $tokenPath = $this->tokenFilePath();
            $this->writePrivateFile($tokenPath, $plainToken . "\n");

            $expiresAt = $now + $ttlSeconds;
            $this->writeState([
                'token_hash' => hash('sha256', $plainToken),
                'token_issued_at' => $now,
                'token_expires_at' => $expiresAt,
                'token_used_at' => null,
                'active_session' => null,
            ]);

            return new SetupTokenChallenge($tokenPath, $now, $expiresAt);
        });
    }

    /**
     * Verify a submitted setup token atomically, consume it, and start an exclusive owner session.
     *
     * @throws SetupOwnershipDenied On missing, wrong, expired, reused token, or active session lock.
     */
    public function verifyAndStartSession(
        string $submittedToken,
        int $sessionTtlSeconds = self::DEFAULT_SESSION_TTL_SECONDS,
    ): SetupSessionState {
        if ($sessionTtlSeconds <= 0 || $sessionTtlSeconds > 7200) {
            throw new InvalidArgumentException('Setup session TTL must be between 1 and 7200 seconds.');
        }

        return $this->withLock(function () use ($submittedToken, $sessionTtlSeconds): SetupSessionState {
            $now = ($this->clock)();
            $state = $this->readState();

            if ($this->hasActiveSession($state, $now)) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_SESSION_LOCKED,
                    423,
                    'Another visitor has already claimed the active setup session.',
                );
            }

            $trimmed = trim($submittedToken);

            if ($trimmed === '') {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_MISSING_TOKEN,
                    403,
                    'A setup ownership token is required.',
                );
            }

            $tokenHash = is_string($state['token_hash'] ?? null) ? $state['token_hash'] : '';

            if ($tokenHash === '') {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_MISSING_TOKEN,
                    403,
                    'No setup token has been issued.',
                );
            }

            if (($state['token_used_at'] ?? null) !== null) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_REUSED_TOKEN,
                    403,
                    'This setup token has already been used.',
                );
            }

            $tokenExpiresAt = is_int($state['token_expires_at'] ?? null) ? $state['token_expires_at'] : 0;

            if ($tokenExpiresAt <= $now) {
                $this->removeTokenFile();

                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_EXPIRED_TOKEN,
                    403,
                    'The setup token has expired. Generate a new token to continue.',
                );
            }

            if (!hash_equals($tokenHash, hash('sha256', $trimmed))) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_WRONG_TOKEN,
                    403,
                    'The supplied setup token is invalid.',
                );
            }

            $sessionId = bin2hex(random_bytes(24));
            $sessionExpiresAt = $now + $sessionTtlSeconds;

            $state['token_used_at'] = $now;
            $state['active_session'] = [
                'session_id_hash' => hash('sha256', $sessionId),
                'started_at' => $now,
                'expires_at' => $sessionExpiresAt,
            ];
            $this->writeState($state);
            $this->removeTokenFile();

            return new SetupSessionState($sessionId, $now, $sessionExpiresAt);
        });
    }

    /**
     * Assert that the caller holds the exclusive active setup session.
     *
     * @throws SetupOwnershipDenied When no active session exists, it expired, or the cookie does not match.
     */
    public function assertActiveSession(?string $sessionId): SetupSessionState
    {
        return $this->withLock(function () use ($sessionId): SetupSessionState {
            $now = ($this->clock)();
            $state = $this->readState();
            $active = is_array($state['active_session'] ?? null) ? $state['active_session'] : null;

            if ($active === null) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_INVALID_SESSION,
                    403,
                    'No active setup session exists. Verify the setup token first.',
                );
            }

            $expiresAt = is_int($active['expires_at'] ?? null) ? $active['expires_at'] : 0;
            $startedAt = is_int($active['started_at'] ?? null) ? $active['started_at'] : 0;
            $expectedHash = is_string($active['session_id_hash'] ?? null) ? $active['session_id_hash'] : '';

            if ($expiresAt <= $now) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_SESSION_EXPIRED,
                    403,
                    'The setup session has expired.',
                );
            }

            $trimmed = $sessionId !== null ? trim($sessionId) : '';

            if ($trimmed === '' || $expectedHash === '' || !hash_equals($expectedHash, hash('sha256', $trimmed))) {
                throw new SetupOwnershipDenied(
                    SetupOwnershipDenied::REASON_SESSION_LOCKED,
                    423,
                    'Setup is locked to another active session.',
                );
            }

            return new SetupSessionState($trimmed, $startedAt, $expiresAt);
        });
    }

    public function tokenFilePath(): string
    {
        return rtrim($this->storageDir, '/' . chr(92)) . '/' . self::TOKEN_FILENAME;
    }

    public function stateFilePath(): string
    {
        return rtrim($this->storageDir, '/' . chr(92)) . '/' . self::STATE_FILENAME;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function hasActiveSession(array $state, int $now): bool
    {
        $active = $state['active_session'] ?? null;

        if (!is_array($active)) {
            return false;
        }

        $expiresAt = is_int($active['expires_at'] ?? null) ? $active['expires_at'] : 0;

        return $expiresAt > $now;
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withLock(callable $fn): mixed
    {
        if (!is_dir($this->storageDir)) {
            throw new RuntimeException('Storage directory does not exist.');
        }

        $lockPath = rtrim($this->storageDir, '/' . chr(92)) . '/' . self::LOCK_FILENAME;
        $handle = fopen($lockPath, 'c+b');

        if ($handle === false) {
            throw new RuntimeException('Unable to open installer setup lock file.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to acquire installer setup lock.');
            }

            return $fn();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readState(): array
    {
        $path = $this->stateFilePath();

        if (!is_file($path)) {
            return [];
        }

        $raw = file_get_contents($path);

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->writePrivateFile($this->stateFilePath(), $json);
    }

    private function writePrivateFile(string $path, string $contents): void
    {
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));

        if (file_put_contents($tmp, $contents) === false) {
            throw new RuntimeException(sprintf('Unable to write %s.', basename($path)));
        }

        @chmod($tmp, 0600);

        if (!rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException(sprintf('Unable to atomically replace %s.', basename($path)));
        }

        @chmod($path, 0600);
    }

    private function removeTokenFile(): void
    {
        $path = $this->tokenFilePath();

        if (is_file($path)) {
            @unlink($path);
        }
    }
}
