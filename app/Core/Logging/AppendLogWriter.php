<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

/**
 * The plain append writer: one file, `LOCK_EX`, nothing else.
 *
 * Correct when something else rotates the file (a host's logrotate, a container runtime) and
 * deliberately simple when nothing does.
 */
final class AppendLogWriter implements LogWriter
{
    public function __construct(
        private readonly string $path,
    ) {
    }

    public function write(string $line): void
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }

        @file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }

    public function path(): string
    {
        return $this->path;
    }
}
