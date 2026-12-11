<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Http\Response;

/**
 * Serves a stored upload with the headers that make the browser treat it as data.
 *
 * Three headers do the work:
 *
 * - **`X-Content-Type-Options: nosniff`** stops the browser from second-guessing the declared type.
 *   Without it, a file whose bytes look like HTML is rendered as HTML whatever the server said.
 * - **`Content-Disposition`** decides whether it opens or downloads. Images are shown inline because
 *   an avatar that downloads is a bug; everything else is an attachment, because a PDF rendered
 *   inline in some viewers is an HTML host.
 * - **`Content-Security-Policy: default-src 'none'; sandbox`** means even if the content is
 *   interpreted as a document, it cannot load anything or run script.
 *
 * `Content-Type` always comes from the guard's detection, never from the stored name or a client
 * header.
 */
final class FileDelivery
{
    /**
     * Types safe to display in the page; everything else is offered as a download.
     *
     * @var list<string>
     */
    public const INLINE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function response(StoredFile $file, bool $forceDownload = false): Response
    {
        $contents = @file_get_contents($file->path);

        if (!is_string($contents)) {
            throw new UploadRejected('The stored file could not be read.');
        }

        $inline = !$forceDownload && in_array($file->mimeType, self::INLINE_TYPES, true);

        return new Response(200, $contents, [
            'Content-Type' => $file->mimeType,
            'Content-Length' => (string) strlen($contents),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $this->disposition($file, $inline),
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    private function disposition(StoredFile $file, bool $inline): string
    {
        return sprintf(
            '%s; filename="%s"',
            $inline ? 'inline' : 'attachment',
            $this->safeFilename($file->originalName)
        );
    }

    /**
     * A filename safe to place inside a quoted header value.
     *
     * Anything outside a conservative set is replaced, so a name cannot close the quote, inject a
     * header, or carry a newline into the response.
     */
    private function safeFilename(string $name): string
    {
        $base = basename(str_replace(['\\', "\0"], ['/', ''], $name));
        $cleaned = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) ?? 'download';

        return $cleaned === '' || $cleaned === '.' || $cleaned === '..' ? 'download' : $cleaned;
    }
}
