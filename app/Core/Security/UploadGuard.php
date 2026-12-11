<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * The upload gate: an allow-list, confirmed by content, then rewritten and renamed.
 *
 * Four checks, and the order matters:
 *
 * 1. **Size and upload error**, before touching the filesystem.
 * 2. **The content's real type**, from `finfo` on the temporary file — never the client's
 *    `Content-Type`, which is a claim.
 * 3. **The extension must match that type.** A `.jpg` that finfo calls `text/x-php` is refused, and
 *    so is a `.php` that finfo calls an image.
 * 4. **No PHP open tag anywhere in the bytes.** This is the check that catches a valid image with a
 *    script appended — a polyglot passes `finfo`, `getimagesize` and every extension check, and is
 *    still executable wherever it is included.
 *
 * A file that passes is **re-encoded** for images (dropping EXIF, comments and anything appended
 * after the image data) and stored under a random name with the canonical extension. The original
 * name is never used for a path.
 */
final class UploadGuard
{
    /**
     * Content type to the only extension allowed to represent it.
     *
     * @var array<string, string>
     */
    public const ALLOWED = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];

    /**
     * @param array<string, string> $allowed Override the allow-list, for a deployment that needs fewer types.
     */
    public function __construct(
        private readonly string $storageDirectory,
        private readonly int $maxBytes = 5_242_880,
        private readonly array $allowed = self::ALLOWED,
    ) {
    }

    public function accept(UploadedFile $file): StoredFile
    {
        if ($file->error !== UPLOAD_ERR_OK) {
            throw UploadRejected::because('the upload did not complete');
        }

        if ($file->size <= 0) {
            throw UploadRejected::because('the file is empty');
        }

        if ($file->size > $this->maxBytes) {
            throw UploadRejected::because('the file is larger than the allowed size');
        }

        if (!is_file($file->temporaryPath)) {
            throw UploadRejected::because('the uploaded file is missing');
        }

        $mimeType = $this->detectMimeType($file->temporaryPath);

        if (!isset($this->allowed[$mimeType])) {
            throw UploadRejected::because('the file type is not allowed');
        }

        $extension = $this->allowed[$mimeType];
        $claimed = strtolower(pathinfo($file->originalName, PATHINFO_EXTENSION));

        if ($claimed !== $extension && !($extension === 'jpg' && $claimed === 'jpeg')) {
            throw UploadRejected::because('the file name does not match its content');
        }

        $contents = @file_get_contents($file->temporaryPath);

        if (!is_string($contents) || $contents === '') {
            throw UploadRejected::because('the file could not be read');
        }

        $this->assertNoPhpTags($contents);

        if ($extension === 'jpg' || $extension === 'png' || $extension === 'webp' || $extension === 'gif') {
            return $this->storeImage($contents, $mimeType, $extension, $file);
        }

        return $this->storeCopy($contents, $mimeType, $extension, $file);
    }

    private function detectMimeType(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($path);

        return is_string($detected) ? strtolower($detected) : '';
    }

    private function assertNoPhpTags(string $contents): void
    {
        // Case-insensitive and anywhere in the file: PHP executes an open tag wherever it appears
        // when the file is included, not only at byte zero.
        if (stripos($contents, '<?php') !== false || stripos($contents, '<?=') !== false) {
            throw UploadRejected::because('the file contains executable markup');
        }
    }

    private function storeImage(string $contents, string $mimeType, string $extension, UploadedFile $file): StoredFile
    {
        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            throw UploadRejected::because('the image could not be decoded');
        }

        $id = bin2hex(random_bytes(16)) . '.' . $extension;
        $path = $this->pathFor($id);

        $written = match ($extension) {
            'jpg' => imagejpeg($image, $path, 90),
            'png' => imagepng($image, $path),
            'webp' => imagewebp($image, $path, 90),
            'gif' => imagegif($image, $path),
            default => throw new RuntimeException('The image type has no encoder.'),
        };

        // No imagedestroy(): it has been a no-op since PHP 8.0 and is deprecated in 8.5.

        if ($written !== true || !is_file($path)) {
            throw new RuntimeException('The image could not be stored.');
        }

        @chmod($path, 0640);

        return new StoredFile($id, $path, $mimeType, (int) filesize($path), $file->originalName);
    }

    private function storeCopy(string $contents, string $mimeType, string $extension, UploadedFile $file): StoredFile
    {
        $id = bin2hex(random_bytes(16)) . '.' . $extension;
        $path = $this->pathFor($id);

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('The file could not be stored.');
        }

        @chmod($path, 0640);

        return new StoredFile($id, $path, $mimeType, (int) filesize($path), $file->originalName);
    }

    private function pathFor(string $id): string
    {
        $directory = rtrim($this->storageDirectory, '/\\');

        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }

        return $directory . DIRECTORY_SEPARATOR . $id;
    }
}
