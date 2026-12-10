<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use InvalidArgumentException;
use JsonException;

/**
 * Removes expired cache files in a bounded, resumable sweep.
 *
 * This is the retention half of the file cache: entries are removed lazily when read, but a cache
 * that is written and never read again — a page that was popular last week — would otherwise stay
 * on disk forever.
 *
 * **It never runs on a request.** ADR 0003 keeps the request path free of directory scans; the
 * sweep is a job (`bin/qa` / the scheduler) that takes a batch, reports what it did, and returns.
 *
 * **It is bounded twice**: by the number of files inspected and by a wall-clock budget. Both are
 * checked before opening the next file, so a slow disk cannot turn one sweep into a long job, and
 * exceeding either is `deferred` rather than an error.
 *
 * **A corrupt entry is removed.** A file that does not decode can never become a valid cache entry
 * again, and leaving it means every sweep re-reads it forever.
 *
 * **The order is the filesystem's, not a recency order.** The adapter hashes keys into filenames,
 * so no filename carries a write time; a sweep therefore samples rather than strictly drains. Runs
 * converge because removed entries leave the directory, and the report says whether the bound was
 * hit so an operator can run it again instead of assuming the cache is clean.
 */
final class CacheSweeper
{
    public function __construct(
        private readonly string $directory,
    ) {
    }

    /**
     * @param int $limit         Maximum number of files to inspect in this run.
     * @param int $timeBudgetMs  Wall-clock budget for this run.
     *
     * @throws InvalidArgumentException When the limit is not positive.
     */
    public function sweep(int $limit = 200, int $timeBudgetMs = 1000): CacheSweepReport
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('A sweep must inspect at least one file.');
        }

        if (!is_dir($this->directory)) {
            return new CacheSweepReport();
        }

        $deadline = microtime(true) + ($timeBudgetMs / 1000);
        $inspected = 0;
        $removed = 0;

        $iterator = new \DirectoryIterator($this->directory);

        foreach ($iterator as $file) {
            if ($file->isDot() || !$file->isFile()) {
                // The `tags` directory is a directory, so it is skipped here rather than scanned.
                continue;
            }

            if (!str_ends_with($file->getFilename(), '.json')) {
                continue;
            }

            if ($inspected >= $limit) {
                return new CacheSweepReport($inspected, $removed, true);
            }

            if (microtime(true) >= $deadline) {
                return new CacheSweepReport($inspected, $removed, true);
            }

            $inspected++;

            if ($this->isExpired($file->getPathname())) {
                @unlink($file->getPathname());
                $removed++;
            }
        }

        return new CacheSweepReport($inspected, $removed, false);
    }

    private function isExpired(string $path): bool
    {
        $contents = @file_get_contents($path);

        if (!is_string($contents)) {
            return true;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return true;
        }

        if (!is_array($decoded) || !array_key_exists('stale', $decoded)) {
            return true;
        }

        $stale = $decoded['stale'];

        return !is_int($stale) || time() > $stale;
    }
}
