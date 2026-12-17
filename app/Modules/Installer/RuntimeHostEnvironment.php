<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Runtime PHP host environment inspector (INS-001).
 */
final class RuntimeHostEnvironment implements HostEnvironment
{
    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function hasExtension(string $extension): bool
    {
        return extension_loaded($extension);
    }

    public function memoryLimitBytes(): int
    {
        $raw = ini_get('memory_limit');

        return is_string($raw) ? self::parseMemoryLimit($raw) : 0;
    }

    public function isDirectoryWritable(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }

    /**
     * Parse a php.ini shorthand byte value (e.g. "128M", "1G", "512K", "-1") into bytes.
     */
    public static function parseMemoryLimit(string $value): int
    {
        $trimmed = trim($value);

        if ($trimmed === '-1') {
            return -1;
        }

        if (preg_match('/^([0-9]+)\s*([KMG])?$/i', $trimmed, $matches) !== 1) {
            return 0;
        }

        $number = (int) $matches[1];
        $unit = strtoupper($matches[2] ?? '');

        return match ($unit) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
