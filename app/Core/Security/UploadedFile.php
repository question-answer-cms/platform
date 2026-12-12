<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * One uploaded file, as the request layer sees it.
 *
 * It is a plain value object rather than `$_FILES` so the guard can be tested with a temporary file
 * it wrote itself, and so nothing downstream has to reach into a superglobal.
 */
final readonly class UploadedFile
{
    public function __construct(
        public string $temporaryPath,
        public string $originalName,
        public string $clientMimeType,
        public int $size,
        public int $error = UPLOAD_ERR_OK,
    ) {
    }
}
