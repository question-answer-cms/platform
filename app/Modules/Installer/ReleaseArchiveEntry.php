<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable descriptor of a single archive entry validated during entry-by-entry staging (UPD-002).
 */
final readonly class ReleaseArchiveEntry
{
    public function __construct(
        public string $name,
        public string $contents = '',
        public bool $isDirectory = false,
        public bool $isSymlink = false,
        public bool $isHardLink = false,
    ) {
    }
}
