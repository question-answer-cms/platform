<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable system health snapshot for administrators (ADMIN-005).
 *
 * Intentionally excludes environment variables, DSNs, credentials, and raw phpinfo().
 */
final readonly class SystemHealthSnapshot
{
    /**
     * @param array<string, bool> $extensions Extension name => loaded status.
     */
    public function __construct(
        public string $phpVersion,
        public array $extensions,
        public string $cacheDriver,
        public bool $cacheOperational,
        public int $queuedJobs,
        public int $failedJobs,
        public string $jobRunnerMode,
        public ?string $jobRunnerLastRunAt,
        public int $diskFreeBytes,
        public int $diskTotalBytes,
        public bool $storageWritable,
    ) {
    }
}
