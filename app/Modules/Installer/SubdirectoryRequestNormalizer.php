<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Normalizes incoming HTTP request paths for subdirectory and no-rewrite (`index.php`)
 * deployments before routing (INS-004).
 *
 * Fail-closed rules:
 * - Requests outside the configured subdirectory boundary (e.g. `/qa-other` when
 *   `basePath` is `/qa`) receive a `404` response.
 * - Paths with control bytes, backslashes, dot-segments (`..`), or scheme-relative
 *   double slashes (`//`) receive a `400` response.
 * - Supports both PATH_INFO fallback (`/qa/index.php/questions/42`) and query fallback
 *   (`/qa/index.php?r=/questions/42`) when URL rewriting is disabled.
 */
final class SubdirectoryRequestNormalizer implements Middleware
{
    public const ATTR_BASE_PATH = 'deployment_base_path';

    public const ATTR_REWRITE_ENABLED = 'deployment_rewrite_enabled';

    public const ATTR_COOKIE_PATH = 'deployment_cookie_path';

    public const ATTR_ORIGINAL_PATH = 'deployment_original_path';

    public function __construct(
        private readonly DeploymentUrlConfig $config,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $path = $request->path;

        if ($this->hasUnsafePathSyntax($path)) {
            return $this->errorResponse(400, 'Malformed request path.');
        }

        $relativePath = $this->stripBasePath($path);

        if ($relativePath === null) {
            return $this->errorResponse(404, 'Not found.');
        }

        $query = $request->query;
        $appPath = $this->stripFrontController($relativePath, $query);

        if ($appPath === null || $this->hasUnsafePathSyntax($appPath)) {
            return $this->errorResponse(400, 'Malformed fallback route path.');
        }

        $attributes = $request->attributes;
        $attributes[self::ATTR_BASE_PATH] = $this->config->basePath;
        $attributes[self::ATTR_REWRITE_ENABLED] = $this->config->rewriteEnabled;
        $attributes[self::ATTR_COOKIE_PATH] = $this->config->cookiePath();
        $attributes[self::ATTR_ORIGINAL_PATH] = $request->path;

        $normalized = new Request(
            method: $request->method,
            path: $appPath,
            query: $query,
            headers: $request->headers,
            cookies: $request->cookies,
            body: $request->body,
            attributes: $attributes,
            scheme: $request->scheme,
            host: $request->host,
            clientIp: $request->clientIp,
        );

        return $next($normalized);
    }

    /**
     * Strip the configured subdirectory base path, enforcing an exact segment boundary.
     *
     * Returns null when the incoming request path lies outside the configured subdirectory.
     */
    private function stripBasePath(string $path): ?string
    {
        $basePath = $this->config->basePath;

        if ($basePath === '') {
            return $path;
        }

        if ($path === $basePath) {
            return '/';
        }

        if (!str_starts_with($path, $basePath . '/')) {
            return null;
        }

        $stripped = substr($path, strlen($basePath));

        return $stripped === '' ? '/' : $stripped;
    }

    /**
     * Strip the front controller prefix (`/index.php`) and optional `?r=/...` query
     * fallback when present.
     *
     * @param array<string, string|list<string>> $query
     */
    private function stripFrontController(string $relativePath, array &$query): ?string
    {
        $frontPath = '/' . $this->config->frontController;

        if ($relativePath === $frontPath) {
            if (!$this->config->rewriteEnabled && array_key_exists('r', $query)) {
                $routeParam = $query['r'];

                if (!is_string($routeParam) || $routeParam === '' || $routeParam[0] !== '/') {
                    return null;
                }

                unset($query['r']);

                return $routeParam;
            }

            return '/';
        }

        if (str_starts_with($relativePath, $frontPath . '/')) {
            $afterController = substr($relativePath, strlen($frontPath));

            if ($afterController === '' || str_starts_with($afterController, '//')) {
                return null;
            }

            return $afterController;
        }

        return $relativePath;
    }

    private function hasUnsafePathSyntax(string $path): bool
    {
        if ($path === '' || $path[0] !== '/') {
            return true;
        }

        if (str_contains($path, '\\') || str_contains($path, "\x7f") || preg_match('/[\x00-\x1f]/', $path) === 1) {
            return true;
        }

        if (str_contains($path, '//')) {
            return true;
        }

        foreach (explode('/', ltrim($path, '/')) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }

    private function errorResponse(int $status, string $message): Response
    {
        return new Response(
            status: $status,
            body: $message,
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
