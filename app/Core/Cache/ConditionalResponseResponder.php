<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Evaluates conditional GET/HEAD validators before rendering so matching requests
 * return HTTP 304 without running the template or query pipeline (PERF-009, ADR 0003 D4).
 *
 * `stale-while-revalidate` is emitted ONLY on public responses where the caller
 * explicitly opts in (`$allowStaleWhileRevalidate === true`).
 */
final class ConditionalResponseResponder
{
    public function __construct(
        private readonly HttpConditional $conditional = new HttpConditional(),
        private readonly HttpCacheHeaders $cacheHeaders = new HttpCacheHeaders(),
    ) {
    }

    /**
     * @param callable(): Response $render Invoked only when the client's validators do not match.
     */
    public function respond(
        Request $request,
        string $etag,
        ?int $lastModified,
        callable $render,
        int $maxAgeSeconds = 300,
        bool $isPublic = true,
        bool $allowStaleWhileRevalidate = false,
        int $staleWhileRevalidateSeconds = 0,
    ): Response {
        $cacheControl = $this->buildCacheControl(
            $isPublic,
            $maxAgeSeconds,
            $allowStaleWhileRevalidate,
            $staleWhileRevalidateSeconds,
        );

        $notModified = $this->conditional->notModified($request, $etag, $lastModified, $cacheControl);

        if ($notModified !== null) {
            return $notModified;
        }

        $response = $render()
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', $cacheControl)
            ->withHeader('Vary', $isPublic ? HttpCacheHeaders::PUBLIC_VARY : HttpCacheHeaders::PRIVATE_VARY);

        if ($lastModified !== null) {
            $response = $response->withHeader('Last-Modified', $this->cacheHeaders->httpDate($lastModified));
        }

        return $response;
    }

    private function buildCacheControl(
        bool $isPublic,
        int $maxAgeSeconds,
        bool $allowStaleWhileRevalidate,
        int $staleWhileRevalidateSeconds,
    ): string {
        if (!$isPublic) {
            return 'private, no-store, max-age=0';
        }

        $directives = ['public', 'max-age=' . max(0, $maxAgeSeconds)];

        if ($allowStaleWhileRevalidate && $staleWhileRevalidateSeconds > 0) {
            $directives[] = 'stale-while-revalidate=' . $staleWhileRevalidateSeconds;
        }

        return implode(', ', $directives);
    }
}
