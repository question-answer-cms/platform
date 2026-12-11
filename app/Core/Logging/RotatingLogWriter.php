<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

use InvalidArgumentException;

/**
 * Size- and date-based rotation with age-based retention, checked on write.
 *
 * **No cron.** Shared hosting frequently has no reliable scheduler, and a log that only rotates
 * when a job runs is a log that fills the disk the week the job stops. The check therefore happens
 * on the write path, where the failure it prevents would occur.
 *
 * **Safe with concurrent writers.** The whole check-write-rotate sequence runs under an exclusive
 * `flock` on the open file, so two PHP processes appending to the same log cannot both decide to
 * rotate and cannot interleave a rotation with a write. Rotation itself uses a unique target name
 * built from the timestamp *and* random bytes: if two processes race past the lock boundary — a
 * reconnect, an NFS hiccup — the second `rename()` fails harmlessly instead of overwriting the
 * first archive.
 *
 * **Retention is age-based and bounded.** Files older than the retention window are deleted, at
 * most a fixed number per rotation, so a directory with thousands of stale files cannot turn one
 * write into a long scan.
 */
final class RotatingLogWriter implements LogWriter
{
    /**
     * Rotated files removed per rotation, at most, so the prune stays bounded.
     */
    public const PRUNE_BATCH = 100;

    public function __construct(
        private readonly string $path,
        private readonly int $maxBytes = 5_242_880,
        private readonly int $retentionDays = 14,
    ) {
        if ($this->maxBytes < 1) {
            throw new InvalidArgumentException('The rotation size must be at least one byte.');
        }

        if ($this->retentionDays < 1) {
            throw new InvalidArgumentException('The retention window must be at least one day.');
        }
    }

    public function write(string $line): void
    {
        $this->ensureDirectory();

        // 'ab', not 'c+b': 'c' opens without truncating but also without appending, so every
        // write would land on the first line and the file would never reach the rotation size.
        $handle = @fopen($this->path, 'ab');

        if ($handle === false) {
            // A logger must never fail the request it observes.
            return;
        }

        $rotated = false;

        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }

            $stat = fstat($handle);
            $size = is_array($stat) ? (int) $stat['size'] : 0;
            $mtime = is_array($stat) ? (int) $stat['mtime'] : time();

            if ($size > 0 && ($size + strlen($line) > $this->maxBytes || $this->isAnotherDay($mtime))) {
                $this->rotate();
                $rotated = true;

                // The open handle still refers to the rotated file, so close it and continue on the
                // fresh path; writing through it would append to the archive.
                flock($handle, LOCK_UN);
                fclose($handle);
                $handle = null;

                $fresh = @fopen($this->path, 'ab');

                if ($fresh === false) {
                    return;
                }

                if (!flock($fresh, LOCK_EX)) {
                    fclose($fresh);

                    return;
                }

                $handle = $fresh;
            }

            fwrite($handle, $line);
        } finally {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }

        if ($rotated) {
            $this->prune();
        }
    }

    /**
     * Delete rotated files older than the retention window.
     *
     * Public so a scheduled job can prune without writing; the write path calls it after a
     * rotation, which is often enough on a busy log and never on a quiet one — acceptable because a
     * quiet log is not a disk problem.
     *
     * @return int How many files were removed.
     */
    public function prune(): int
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            return 0;
        }

        $cutoff = time() - ($this->retentionDays * 86400);
        $removed = 0;

        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.log') ?: [] as $candidate) {
            if ($removed >= self::PRUNE_BATCH) {
                break;
            }

            // Compare normalised paths: glob and dirname disagree about separators on Windows.
            if (self::normalise($candidate) === self::normalise($this->path) || !is_file($candidate)) {
                continue;
            }

            $mtime = @filemtime($candidate);

            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($candidate);
                $removed++;
            }
        }

        return $removed;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function retentionDays(): int
    {
        return $this->retentionDays;
    }

    private function rotate(): void
    {
        @rename($this->path, $this->rotationTarget());
    }

    private function rotationTarget(): string
    {
        $base = preg_replace('/\.log$/', '', $this->path) ?? $this->path;

        return sprintf(
            '%s-%s-%s.log',
            $base,
            gmdate('Ymd-His'),
            bin2hex(random_bytes(3)),
        );
    }

    private static function normalise(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    private function isAnotherDay(int $mtime): bool
    {
        return gmdate('Y-m-d', $mtime) !== gmdate('Y-m-d');
    }

    private function ensureDirectory(): void
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }
    }
}
