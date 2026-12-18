<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Persists resumable installation progress in private storage/ with 0600 permissions (INS-003).
 */
final class InstallStateJournal
{
    private const FILENAME = 'install-resume.json';

    public function __construct(
        private readonly string $storageDir,
    ) {
    }

    public function path(): string
    {
        return rtrim($this->storageDir, '/' . chr(92)) . '/' . self::FILENAME;
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $path = $this->path();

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
    public function write(array $state): void
    {
        $path = $this->path();
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        if (file_put_contents($tmp, $json) === false) {
            throw new RuntimeException('Unable to write installation resume journal.');
        }

        @chmod($tmp, 0600);

        if (!rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('Unable to atomically update installation resume journal.');
        }

        @chmod($path, 0600);
    }
}
