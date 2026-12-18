<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Immutable deployment URL, subdirectory base-path, rewrite mode, and cookie-scope
 * configuration (INS-004).
 *
 * Enforces strict validation on origin, subdirectory path, front controller name, and
 * RFC 6265bis cookie prefixes (`__Host-` only when `Secure` and `Path=/`; `__Secure-`
 * when deployed under a subdirectory).
 */
final readonly class DeploymentUrlConfig
{
    public string $origin;

    public string $basePath;

    public bool $rewriteEnabled;

    public string $frontController;

    public function __construct(
        string $origin,
        string $basePath = '',
        bool $rewriteEnabled = true,
        string $frontController = 'index.php',
    ) {
        $this->origin = self::normalizeOrigin($origin);
        $this->basePath = self::normalizeBasePath($basePath);
        $this->rewriteEnabled = $rewriteEnabled;
        $this->frontController = self::normalizeFrontController($frontController);
    }

    /**
     * Parse a full canonical base URL (origin + optional subdirectory path), e.g.
     * `https://example.com/community/qa`.
     */
    public static function fromBaseUrl(
        string $baseUrl,
        bool $rewriteEnabled = true,
        string $frontController = 'index.php',
    ): self {
        $trimmed = trim($baseUrl);

        if ($trimmed === '' || self::hasControlOrSpace($trimmed)) {
            throw new InvalidArgumentException('Base URL must not be empty or contain whitespace, control bytes, or backslashes.');
        }

        if (str_contains($trimmed, '?') || str_contains($trimmed, '#') || str_contains($trimmed, '@')) {
            throw new InvalidArgumentException('Base URL must not contain userinfo, query string, or fragment.');
        }

        $parts = parse_url($trimmed);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException(sprintf('Base URL "%s" must include scheme and host.', $baseUrl));
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . (string) $parts['port'] : '';
        $path = isset($parts['path']) ? (string) $parts['path'] : '';

        return new self(
            origin: $scheme . '://' . $host . $port,
            basePath: $path,
            rewriteEnabled: $rewriteEnabled,
            frontController: $frontController,
        );
    }

    /**
     * Detect the subdirectory base path from `SCRIPT_NAME` while keeping the origin
     * pinned to the operator-trusted canonical origin (never trusting `Host` or
     * `X-Forwarded-*` headers).
     *
     * @param array<string, mixed> $server
     */
    public static function detectFromServer(
        array $server,
        string $trustedOrigin,
        bool $rewriteEnabled = true,
        string $frontController = 'index.php',
    ): self {
        $normalizedController = self::normalizeFrontController($frontController);
        $rawScriptName = $server['SCRIPT_NAME'] ?? '';
        $scriptName = is_string($rawScriptName) ? str_replace('\\', '/', $rawScriptName) : '';

        $basePath = '';

        if ($scriptName !== '' && $scriptName[0] === '/') {
            $suffix = '/' . $normalizedController;

            if (str_ends_with($scriptName, $suffix)) {
                $basePath = substr($scriptName, 0, -strlen($suffix));
            } else {
                $dir = dirname($scriptName);
                $basePath = ($dir === '/' || $dir === '.' || $dir === '\\') ? '' : $dir;
            }
        }

        return new self(
            origin: $trustedOrigin,
            basePath: $basePath,
            rewriteEnabled: $rewriteEnabled,
            frontController: $normalizedController,
        );
    }

    public function isHttps(): bool
    {
        return str_starts_with($this->origin, 'https://');
    }

    /**
     * Canonical base URL including the subdirectory base path, without trailing slash.
     */
    public function canonicalBaseUrl(): string
    {
        return $this->origin . $this->basePath;
    }

    /**
     * Prefix prepended to application routes (`''`, `'/qa'`, `'/index.php'`, or `'/qa/index.php'`).
     */
    public function routePrefix(): string
    {
        if ($this->rewriteEnabled) {
            return $this->basePath;
        }

        return $this->basePath . '/' . $this->frontController;
    }

    /**
     * Prefix prepended to static asset paths (`''` or `'/qa'`); never includes `index.php`.
     */
    public function assetPrefix(): string
    {
        return $this->basePath;
    }

    /**
     * Cookie `Path` attribute scoped to the installation directory (`'/'` or `'/qa/'`).
     */
    public function cookiePath(): string
    {
        return $this->basePath === '' ? '/' : $this->basePath . '/';
    }

    /**
     * Compute an RFC 6265bis-compliant cookie name for this deployment.
     *
     * `__Host-` is only valid when `Secure` is set and `Path=/`; subdirectory deployments
     * use `__Secure-` over HTTPS so browsers accept the cookie while keeping it scoped
     * to `cookiePath()`.
     */
    public function cookieName(string $baseName, ?bool $secure = null): string
    {
        if ($baseName === '' || preg_match('/^[A-Za-z0-9._-]+$/', $baseName) !== 1) {
            throw new InvalidArgumentException('Cookie base name contains disallowed characters.');
        }

        if (str_starts_with($baseName, '__Host-') || str_starts_with($baseName, '__Secure-')) {
            throw new InvalidArgumentException('Pass the unprefixed cookie base name; prefixing is managed by DeploymentUrlConfig.');
        }

        $isSecure = $secure ?? $this->isHttps();

        if ($isSecure && $this->basePath === '') {
            return '__Host-' . $baseName;
        }

        if ($isSecure) {
            return '__Secure-' . $baseName;
        }

        return $baseName;
    }

    /**
     * Format a hardened `Set-Cookie` header value scoped to this deployment's `cookiePath()`.
     */
    public function formatSetCookieHeader(
        string $baseName,
        string $value,
        int $maxAge = 0,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
        ?bool $secure = null,
    ): string {
        if (self::hasControlOrSpace($value) || preg_match('/[;,]/', $value) === 1) {
            throw new InvalidArgumentException('Cookie value contains disallowed characters.');
        }

        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported SameSite attribute "%s".', $sameSite));
        }

        $isSecure = $secure ?? $this->isHttps();

        if ($sameSite === 'None' && !$isSecure) {
            throw new InvalidArgumentException('SameSite=None cookies require Secure=true.');
        }

        $parts = [
            $this->cookieName($baseName, $isSecure) . '=' . $value,
            'Path=' . $this->cookiePath(),
        ];

        if ($maxAge > 0) {
            $parts[] = 'Max-Age=' . $maxAge;
        }

        if ($isSecure) {
            $parts[] = 'Secure';
        }

        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }

        $parts[] = 'SameSite=' . $sameSite;

        return implode('; ', $parts);
    }

    private static function normalizeOrigin(string $origin): string
    {
        $trimmed = rtrim(trim($origin), '/');

        if ($trimmed === '' || self::hasControlOrSpace($trimmed)) {
            throw new InvalidArgumentException('Origin must not be empty or contain whitespace, control bytes, or backslashes.');
        }

        if (str_contains($trimmed, '@') || str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
            throw new InvalidArgumentException('Origin must not contain userinfo, query, or fragment.');
        }

        $parts = parse_url($trimmed);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException(sprintf('Invalid origin "%s".', $origin));
        }

        if (isset($parts['path']) && $parts['path'] !== '') {
            throw new InvalidArgumentException(sprintf('Origin "%s" must not include a path; pass subdirectory via basePath.', $origin));
        }

        $scheme = strtolower((string) $parts['scheme']);

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException(sprintf('Origin scheme must be http or https, got "%s".', $scheme));
        }

        $host = strtolower((string) $parts['host']);

        if ($host === '') {
            throw new InvalidArgumentException('Origin host must not be empty.');
        }

        if (isset($parts['port'])) {
            return $scheme . '://' . $host . ':' . $parts['port'];
        }

        return $scheme . '://' . $host;
    }

    private static function normalizeBasePath(string $basePath): string
    {
        $trimmed = trim($basePath);

        if ($trimmed === '' || $trimmed === '/') {
            return '';
        }

        if (self::hasControlOrSpace($trimmed) || str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
            throw new InvalidArgumentException('Base path contains disallowed characters.');
        }

        if ($trimmed[0] !== '/') {
            throw new InvalidArgumentException(sprintf('Base path "%s" must start with "/".', $basePath));
        }

        $withoutTrailing = rtrim($trimmed, '/');

        if ($withoutTrailing === '') {
            return '';
        }

        if (str_contains($withoutTrailing, '//')) {
            throw new InvalidArgumentException(sprintf('Base path "%s" must not contain empty segments.', $basePath));
        }

        foreach (explode('/', ltrim($withoutTrailing, '/')) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException(sprintf('Base path "%s" contains invalid dot-segments.', $basePath));
            }
        }

        return $withoutTrailing;
    }

    private static function normalizeFrontController(string $frontController): string
    {
        $trimmed = trim($frontController);

        if ($trimmed === '' || preg_match('/^[A-Za-z0-9._-]+\.php$/', $trimmed) !== 1 || str_contains($trimmed, '..')) {
            throw new InvalidArgumentException(sprintf('Invalid front controller filename "%s".', $frontController));
        }

        return $trimmed;
    }

    private static function hasControlOrSpace(string $value): bool
    {
        return str_contains($value, '\\')
            || str_contains($value, "\x7f")
            || preg_match('/[\x00-\x20]/', $value) === 1;
    }
}
