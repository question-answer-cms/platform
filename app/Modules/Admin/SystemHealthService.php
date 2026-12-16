<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\CacheStore;
use QuestionAnswer\Contracts\Logging\Redactor;
use RuntimeException;
use Throwable;

/**
 * Collects admin-only system health metrics (PHP, extensions, cache, queue, job runner,
 * and disk state) without ever exposing secrets or environment dumps (ADMIN-005).
 */
final class SystemHealthService
{
    /**
     * @var list<string>
     */
    private const CHECKED_EXTENSIONS = [
        'sodium',
        'pdo_mysql',
        'mbstring',
        'intl',
        'gd',
        'xmlwriter',
        'zlib',
        'opcache',
    ];

    /**
     * @var callable(): array{queued: int, failed: int, runnerMode: string, lastRunAt: ?string}
     */
    private $queueProbe;

    /**
     * @param callable(): array{queued: int, failed: int, runnerMode: string, lastRunAt: ?string} $queueProbe
     */
    public function __construct(
        private readonly CacheStore $cache,
        private readonly Redactor $redactor,
        private readonly string $cacheDriver,
        private readonly string $storagePath,
        callable $queueProbe,
    ) {
        $this->queueProbe = $queueProbe;
    }

    /**
     * @throws RuntimeException When the actor is not an authenticated admin session.
     */
    public function inspect(Actor $actor): SystemHealthSnapshot
    {
        $this->assertAdmin($actor);

        $extensions = [];

        foreach (self::CHECKED_EXTENSIONS as $ext) {
            $extensions[$ext] = extension_loaded($ext);
        }

        $cacheOperational = $this->probeCache();
        $queue = ($this->queueProbe)();

        $storageWritable = is_dir($this->storagePath) && is_writable($this->storagePath);
        $diskFree = is_dir($this->storagePath) ? @disk_free_space($this->storagePath) : false;
        $diskTotal = is_dir($this->storagePath) ? @disk_total_space($this->storagePath) : false;

        return new SystemHealthSnapshot(
            phpVersion: PHP_VERSION,
            extensions: $extensions,
            cacheDriver: $this->redactor->redactString($this->cacheDriver),
            cacheOperational: $cacheOperational,
            queuedJobs: max(0, $queue['queued']),
            failedJobs: max(0, $queue['failed']),
            jobRunnerMode: $this->redactor->redactString($queue['runnerMode']),
            jobRunnerLastRunAt: $queue['lastRunAt'] !== null ? $this->redactor->redactString($queue['lastRunAt']) : null,
            diskFreeBytes: is_float($diskFree) ? (int) max(0.0, $diskFree) : 0,
            diskTotalBytes: is_float($diskTotal) ? (int) max(0.0, $diskTotal) : 0,
            storageWritable: $storageWritable,
        );
    }

    private function probeCache(): bool
    {
        $probeKey = '__health_probe_' . bin2hex(random_bytes(4));

        try {
            $written = $this->cache->set($probeKey, 'ok', 10);
            $read = $this->cache->get($probeKey);
            $this->cache->delete($probeKey);

            return $written && $read === 'ok';
        } catch (Throwable) {
            return false;
        }
    }

    private function assertAdmin(Actor $actor): void
    {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
        ) {
            throw new RuntimeException('Administrator session is required to view system health.');
        }
    }
}
