<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Performance;

/**
 * The OPcache configuration a host actually has.
 *
 * This is a snapshot of `ini_get()` values, not a recommendation: the assessment step decides what,
 * if anything, an operator should change. Keeping the snapshot and the judgement separate is what
 * makes the judgement testable without running under a particular `php.ini`.
 */
final readonly class OpCacheSettings
{
    public function __construct(
        public bool $enabled = false,
        public bool $cliEnabled = false,
        public int $memoryMb = 0,
        public int $maxAcceleratedFiles = 0,
        public int $internedStringsMb = 0,
        public bool $validateTimestamps = true,
        public int $revalidateFreqSeconds = 0,
        public string $jit = 'disable',
        public int $jitBufferMb = 0,
        public ?string $preloadFile = null,
        public ?string $fileCache = null,
    ) {
    }

    public function preloadConfigured(): bool
    {
        return $this->preloadFile !== null && $this->preloadFile !== '';
    }

    public function fileCacheConfigured(): bool
    {
        return $this->fileCache !== null && $this->fileCache !== '';
    }
}
