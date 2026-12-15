<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * Lifecycle thresholds, in days.
 *
 * Archiving hides content that is old; purging removes the trace. Both are **operator choices**, so
 * the values come from settings and are validated here rather than being baked into the service —
 * and a zero means "off", because an installation may want neither.
 */
final readonly class LifecycleSettings
{
    public function __construct(
        public int $archiveAfterDays = 365,
        public int $purgeAfterDays = 1095,
    ) {
        if ($this->archiveAfterDays < 0 || $this->purgeAfterDays < 0) {
            throw new \InvalidArgumentException('Lifecycle thresholds cannot be negative.');
        }

        if ($this->archiveAfterDays > 0 && $this->purgeAfterDays > 0 && $this->purgeAfterDays < $this->archiveAfterDays) {
            throw new \InvalidArgumentException('Purge must not happen before archiving.');
        }
    }
}
