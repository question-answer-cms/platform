<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * A file that passed the guard and is now on disk under a name the application chose.
 *
 * `id` is the stored name (random, with the canonical extension); `originalName` is kept only for
 * the `Content-Disposition` header and for display, never for a path.
 */
final readonly class StoredFile
{
    public function __construct(
        public string $id,
        public string $path,
        public string $mimeType,
        public int $size,
        public string $originalName,
    ) {
    }
}
