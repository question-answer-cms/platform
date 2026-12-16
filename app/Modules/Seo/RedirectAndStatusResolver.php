<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Enforces single-hop 301 redirects (slug map + trailing-slash/case normalization)
 * and distinct HTTP 404 (absent) vs HTTP 410 (permanently removed) responses (SEO-002, ADR 0002 D3).
 *
 * Redirect targets are strictly validated as root-relative paths to prevent open redirects
 * and CRLF header injection. Multi-hop chains in the stored map are collapsed into a single
 * 301 hop, and redirect cycles fail closed.
 */
final class RedirectAndStatusResolver
{
    private const MAX_CHAIN_DEPTH = 16;

    /**
     * Normalized source path => final single-hop destination path.
     *
     * @var array<string, string>
     */
    private readonly array $redirects;

    /**
     * Set of normalized paths that have been permanently removed (HTTP 410 Gone).
     *
     * @var array<string, true>
     */
    private readonly array $gonePaths;

    /**
     * @param array<string, string> $redirectMap Stored slug rename map (`oldPath => newPath`).
     * @param list<string>          $gonePaths   Permanently removed resource paths (tombstones).
     *
     * @throws InvalidArgumentException When a path is unsafe, external, or forms a redirect cycle.
     */
    public function __construct(array $redirectMap = [], array $gonePaths = [])
    {
        $rawMap = [];

        foreach ($redirectMap as $source => $target) {
            $cleanSource = self::assertSafeInternalPath($source, 'Redirect source');
            $cleanTarget = self::assertSafeInternalPath($target, 'Redirect target');

            $normalizedSource = self::normalizeCanonicalPath($cleanSource);
            $normalizedTarget = self::normalizeCanonicalPath($cleanTarget);

            if ($normalizedSource === $normalizedTarget) {
                throw new InvalidArgumentException(sprintf(
                    'Self-redirect cycle detected for "%s".',
                    $normalizedSource
                ));
            }

            $rawMap[$normalizedSource] = $normalizedTarget;
        }

        // Collapse any multi-hop chains at construction time so every redirect is strictly single-hop.
        $collapsed = [];

        foreach ($rawMap as $source => $target) {
            $current = $target;
            $visited = [$source => true];
            $hops = 0;

            while (isset($rawMap[$current])) {
                if (isset($visited[$current])) {
                    throw new InvalidArgumentException(sprintf(
                        'Redirect cycle detected involving "%s".',
                        $source
                    ));
                }

                $visited[$current] = true;
                $current = $rawMap[$current];
                $hops++;

                if ($hops > self::MAX_CHAIN_DEPTH) {
                    throw new InvalidArgumentException(sprintf(
                        'Redirect chain for "%s" exceeds maximum depth (%d).',
                        $source,
                        self::MAX_CHAIN_DEPTH
                    ));
                }
            }

            $collapsed[$source] = $current;
        }

        $gone = [];

        foreach ($gonePaths as $path) {
            $clean = self::assertSafeInternalPath($path, 'Gone path');
            $gone[self::normalizeCanonicalPath($clean)] = true;
        }

        $this->redirects = $collapsed;
        $this->gonePaths = $gone;
    }

    /**
     * Resolve a single-hop 301 redirect for trailing-slash/case normalization and/or stored
     * slug renames. Returns null when the path is already canonical and has no redirect.
     */
    public function resolveRedirect(string $requestPath): ?Response
    {
        $clean = self::assertSafeInternalPath($requestPath, 'Request path');
        $normalized = self::normalizeCanonicalPath($clean);
        $destination = $this->redirects[$normalized] ?? $normalized;

        if ($destination === $clean) {
            return null;
        }

        return new Response(
            status: 301,
            body: '',
            headers: [
                'Location' => $destination,
                'Cache-Control' => 'public, max-age=31536000',
            ],
        );
    }

    /**
     * Resolve the distinct error status for a missing resource:
     * - 410 Gone when the resource was permanently removed (tombstoned).
     * - 404 Not Found when the resource never existed.
     *
     * Never returns a soft-404 (200).
     */
    public function resolveMissingStatus(string $requestPath): Response
    {
        $clean = self::assertSafeInternalPath($requestPath, 'Request path');
        $normalized = self::normalizeCanonicalPath($clean);

        if (isset($this->gonePaths[$normalized])) {
            return new Response(
                status: 410,
                body: 'Gone',
                headers: [
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'X-Robots-Tag' => RobotsDirective::NOINDEX_NOFOLLOW->toHeaderValue(),
                    'Cache-Control' => 'public, max-age=3600',
                ],
            );
        }

        return new Response(
            status: 404,
            body: 'Not Found',
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Robots-Tag' => RobotsDirective::NOINDEX_NOFOLLOW->toHeaderValue(),
                'Cache-Control' => 'no-store',
            ],
        );
    }

    private static function assertSafeInternalPath(string $path, string $label): string
    {
        if (
            $path === ''
            || $path[0] !== '/'
            || str_starts_with($path, '/' . '/')
            || str_contains($path, chr(92))
            || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
        ) {
            throw new InvalidArgumentException(sprintf(
                '%s must be a safe root-relative path, got "%s".',
                $label,
                $path
            ));
        }

        return $path;
    }

    private static function normalizeCanonicalPath(string $path): string
    {
        $collapsed = preg_replace('#/+#', '/', $path) ?? $path;
        $lower = strtolower($collapsed);

        if ($lower !== '/' && str_ends_with($lower, '/')) {
            $lower = rtrim($lower, '/');
        }

        return $lower === '' ? '/' : $lower;
    }
}
