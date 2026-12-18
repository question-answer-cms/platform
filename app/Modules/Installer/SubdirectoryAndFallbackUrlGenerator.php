<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\UrlGenerator;

/**
 * Decorates a `UrlGenerator` to emit canonical route URLs and static asset URLs for
 * root, subdirectory, and `index.php` no-rewrite deployments (INS-004).
 *
 * Route URLs use `DeploymentUrlConfig::routePrefix()` (including `/index.php` when
 * rewriting is disabled), whereas static asset URLs use `DeploymentUrlConfig::assetPrefix()`
 * (always bypassing `/index.php` so static files are served directly by the web server).
 */
final class SubdirectoryAndFallbackUrlGenerator implements UrlGenerator
{
    public function __construct(
        private readonly UrlGenerator $inner,
        private readonly DeploymentUrlConfig $config,
    ) {
    }

    public function config(): DeploymentUrlConfig
    {
        return $this->config;
    }

    public function path(string $routeName, array $parameters = [], array $query = []): string
    {
        $innerPath = $this->inner->path($routeName, $parameters, $query);

        if ($innerPath === '' || $innerPath[0] !== '/' || str_contains($innerPath, "\x7f") || preg_match('/[\x00-\x1f]/', $innerPath) === 1) {
            throw new InvalidArgumentException('Inner URL generator returned an invalid path.');
        }

        $queryPos = strpos($innerPath, '?');
        $pathPart = $queryPos === false ? $innerPath : substr($innerPath, 0, $queryPos);
        $queryPart = $queryPos === false ? '' : substr($innerPath, $queryPos);

        $prefix = $this->config->routePrefix();
        $combined = $prefix === '' ? $pathPart : $prefix . $pathPart;

        return $combined . $queryPart;
    }

    public function absolute(string $routeName, array $parameters = [], array $query = []): string
    {
        return $this->config->origin . $this->path($routeName, $parameters, $query);
    }

    /**
     * Generate a deployment-aware root-relative URL for a static asset under `public/`.
     *
     * Never routes through `index.php`, even when URL rewriting is disabled.
     */
    public function asset(string $assetPath): string
    {
        $trimmed = trim($assetPath);

        if (
            $trimmed === ''
            || str_contains($trimmed, '\\')
            || str_contains($trimmed, '#')
            || str_contains($trimmed, "\x7f")
            || preg_match('/[\x00-\x20]/', $trimmed) === 1
        ) {
            throw new InvalidArgumentException('Asset path must not be empty or contain control bytes, whitespace, backslashes, or fragments.');
        }

        if (str_starts_with($trimmed, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $trimmed) === 1) {
            throw new InvalidArgumentException(sprintf('Asset path "%s" must be relative, not an absolute or scheme-relative URL.', $assetPath));
        }

        $queryPos = strpos($trimmed, '?');
        $pathPart = $queryPos === false ? $trimmed : substr($trimmed, 0, $queryPos);
        $queryPart = $queryPos === false ? '' : substr($trimmed, $queryPos);

        $normalized = ltrim($pathPart, '/');

        if ($normalized === '' || str_contains($normalized, '//')) {
            throw new InvalidArgumentException(sprintf('Asset path "%s" is invalid.', $assetPath));
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException(sprintf('Asset path "%s" must not contain dot-segments.', $assetPath));
            }
        }

        return $this->config->assetPrefix() . '/' . $normalized . $queryPart;
    }

    /**
     * Generate an absolute canonical URL for a static asset.
     */
    public function absoluteAsset(string $assetPath): string
    {
        return $this->config->origin . $this->asset($assetPath);
    }
}
