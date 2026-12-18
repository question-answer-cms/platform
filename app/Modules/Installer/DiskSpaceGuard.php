<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Verifies sufficient free disk space before staging, backing up, or applying an update (UPD-007).
 */
final class DiskSpaceGuard
{
    public const DEFAULT_SAFETY_MULTIPLIER = 3;

    /** @var (callable(string): (float|false)) */
    private $freeSpaceProbe;

    /**
     * @param (callable(string): (float|false))|null $freeSpaceProbe Optional probe for deterministic full-disk tests.
     */
    public function __construct(?callable $freeSpaceProbe = null)
    {
        $this->freeSpaceProbe = $freeSpaceProbe ?? static fn (string $path): float|false => @disk_free_space($path);
    }

    /**
     * Assert that $path has enough free space for $requiredBytes * $safetyMultiplier.
     *
     * @throws RuntimeException When disk space cannot be determined or is insufficient.
     */
    public function assertSufficientSpace(
        string $path,
        int $requiredBytes,
        int $safetyMultiplier = self::DEFAULT_SAFETY_MULTIPLIER,
    ): void {
        $needed = max(1, $requiredBytes) * max(1, $safetyMultiplier);
        $available = ($this->freeSpaceProbe)($path);

        if ($available === false || $available < $needed) {
            $availInt = $available === false ? 0 : (int) floor($available);

            throw new RuntimeException(sprintf(
                'Insufficient disk space at "%s": %d bytes free, %d bytes required.',
                $path,
                $availInt,
                $needed,
            ));
        }
    }
}
