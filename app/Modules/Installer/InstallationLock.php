<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;
use RuntimeException;

/**
 * Persistent installation lock stored in private storage (INS-005).
 *
 * Once locked, installer routes return 404 via `InstallerLockMiddleware`.
 * Fail-closed: if the lock file exists on disk (even if corrupted or unreadable),
 * `isLocked()` returns true so file tampering cannot re-enable the installer.
 */
final class InstallationLock
{
    public const DEFAULT_FILENAME = 'installed.lock';

    private readonly string $storageDir;

    private readonly string $lockFile;

    public function __construct(
        string $storageDir,
        string $filename = self::DEFAULT_FILENAME,
    ) {
        $trimmedDir = rtrim($storageDir, "/\\");

        if ($trimmedDir === '') {
            throw new InvalidArgumentException('Storage directory must not be empty.');
        }

        if ($filename === '' || preg_match('/^[A-Za-z0-9._-]+$/', $filename) !== 1 || str_contains($filename, '..')) {
            throw new InvalidArgumentException(sprintf('Invalid lock filename "%s".', $filename));
        }

        $this->storageDir = $trimmedDir;
        $this->lockFile = $trimmedDir . DIRECTORY_SEPARATOR . $filename;
    }

    public function lockFilePath(): string
    {
        return $this->lockFile;
    }

    /**
     * Returns true whenever the installation lock file exists (fail-closed even if malformed).
     */
    public function isLocked(): bool
    {
        clearstatcache(true, $this->lockFile);

        return file_exists($this->lockFile);
    }

    /**
     * Atomically create the installation lock file with 0600 permissions.
     *
     * @throws RuntimeException When already locked or when writing fails.
     */
    public function lock(string $installedVersion, ?int $installedAt = null): void
    {
        if (trim($installedVersion) === '') {
            throw new InvalidArgumentException('Installed version must not be empty.');
        }

        if ($this->isLocked()) {
            throw new RuntimeException('Installation is already locked.');
        }

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0700, true) && !is_dir($this->storageDir)) {
            throw new RuntimeException(sprintf('Unable to create storage directory "%s".', $this->storageDir));
        }

        $payload = json_encode(
            [
                'locked' => true,
                'installed_at' => $installedAt ?? time(),
                'version' => trim($installedVersion),
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        $tmpFile = $this->lockFile . '.tmp.' . bin2hex(random_bytes(8));

        if (@file_put_contents($tmpFile, $payload . "\n", LOCK_EX) === false) {
            @unlink($tmpFile);

            throw new RuntimeException('Failed to write temporary installation lock file.');
        }

        @chmod($tmpFile, 0600);

        if (!@rename($tmpFile, $this->lockFile)) {
            @unlink($tmpFile);

            throw new RuntimeException('Failed to atomically commit installation lock file.');
        }

        @chmod($this->lockFile, 0600);
        clearstatcache(true, $this->lockFile);
    }

    /**
     * Read lock metadata for authenticated administrator diagnostics.
     *
     * @return array{installed_at: int, version: string}|null
     */
    public function metadata(): ?array
    {
        if (!$this->isLocked() || !is_file($this->lockFile)) {
            return null;
        }

        $raw = @file_get_contents($this->lockFile);

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (
            !is_array($decoded)
            || !is_int($decoded['installed_at'] ?? null)
            || !is_string($decoded['version'] ?? null)
        ) {
            return null;
        }

        return [
            'installed_at' => $decoded['installed_at'],
            'version' => $decoded['version'],
        ];
    }
}
