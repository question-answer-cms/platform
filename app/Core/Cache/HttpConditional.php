<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Answers a conditional request with 304 when the client already has the bytes.
 *
 * Two rules from RFC 9110 decide the behaviour, and both are easy to get wrong:
 *
 * 1. **`If-None-Match` takes precedence over `If-Modified-Since`.** If the client sent an ETag and
 *    it does not match, the response is a full 200 even when the date says otherwise — the ETag is
 *    the stronger validator, and falling through would serve stale bytes.
 * 2. **`If-None-Match` uses the weak comparison.** A client's `W/"abc"` matches our `"abc"`, because
 *    the comparison is about semantic equivalence, not byte equality; refusing that match would
 *    just make the client download the body again.
 *
 * Only GET and HEAD are conditional. A POST that carries `If-None-Match` is not asking for a 304.
 *
 * A 304 carries the validators and the cache policy but no body and no `Content-Type` — a body on a
 * 304 is a protocol error that some clients treat as the payload.
 */
final class HttpConditional
{
    public function notModified(
        Request $request,
        string $etag,
        ?int $lastModified,
        ?string $cacheControl = null,
    ): ?Response {
        $method = strtoupper($request->method);

        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }

        $ifNoneMatch = $request->header('if-none-match');

        if ($ifNoneMatch !== null) {
            return $this->matchesEtag($ifNoneMatch, $etag)
                ? $this->notModifiedResponse($etag, $lastModified, $cacheControl)
                : null;
        }

        $ifModifiedSince = $request->header('if-modified-since');

        if ($ifModifiedSince !== null && $lastModified !== null) {
            $since = strtotime($ifModifiedSince);

            if ($since !== false && $lastModified <= $since) {
                return $this->notModifiedResponse($etag, $lastModified, $cacheControl);
            }
        }

        return null;
    }

    private function matchesEtag(string $header, string $etag): bool
    {
        $candidates = array_map('trim', explode(',', $header));
        $normalised = $this->stripWeak($etag);

        foreach ($candidates as $candidate) {
            if ($candidate === '*') {
                return true;
            }

            if ($this->stripWeak($candidate) === $normalised) {
                return true;
            }
        }

        return false;
    }

    private function stripWeak(string $etag): string
    {
        $trimmed = trim($etag);

        return str_starts_with($trimmed, 'W/') ? substr($trimmed, 2) : $trimmed;
    }

    private function notModifiedResponse(string $etag, ?int $lastModified, ?string $cacheControl): Response
    {
        $headers = ['ETag' => $etag];

        if ($lastModified !== null) {
            $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $lastModified) . ' GMT';
        }

        if ($cacheControl !== null) {
            $headers['Cache-Control'] = $cacheControl;
        }

        return new Response(304, '', $headers);
    }
}
