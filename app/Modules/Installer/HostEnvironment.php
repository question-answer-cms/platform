<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Abstraction over local PHP host capabilities for deterministic preflight testing (INS-001).
 */
interface HostEnvironment
{
    public function phpVersion(): string;

    public function hasExtension(string $extension): bool;

    /**
     * Configured PHP memory_limit in bytes, or -1 when unlimited.
     */
    public function memoryLimitBytes(): int;

    public function isDirectoryWritable(string $path): bool;
}
