<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Middleware that makes all installer routes return a generic 404 once installation
 * is locked (INS-005).
 *
 * Matches configured route prefixes case-insensitively on exact segment boundaries
 * (so `/install`, `/install/`, `/INSTALL/step-2` return 404 while `/installations`
 * continues normally) and never discloses that an installer exists or was locked.
 */
final class InstallerLockMiddleware implements Middleware
{
    /**
     * @var list<string>
     */
    public const DEFAULT_PREFIXES = ['/install', '/setup'];

    /**
     * @var list<string>
     */
    private readonly array $prefixes;

    /**
     * @param list<string> $installerPrefixes
     */
    public function __construct(
        private readonly InstallationLock $lock,
        array $installerPrefixes = self::DEFAULT_PREFIXES,
    ) {
        if ($installerPrefixes === []) {
            throw new InvalidArgumentException('At least one installer route prefix must be configured.');
        }

        $normalized = [];

        foreach ($installerPrefixes as $prefix) {
            $trimmed = rtrim(strtolower(trim($prefix)), '/');

            if ($trimmed === '' || $trimmed[0] !== '/') {
                throw new InvalidArgumentException(sprintf('Invalid installer route prefix "%s".', $prefix));
            }

            $normalized[] = $trimmed;
        }

        $this->prefixes = array_values(array_unique($normalized));
    }

    public function process(Request $request, callable $next): Response
    {
        if ($this->lock->isLocked() && $this->isInstallerPath($request->path)) {
            return new Response(
                status: 404,
                body: 'Not Found',
                headers: [
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        return $next($request);
    }

    private function isInstallerPath(string $path): bool
    {
        $lower = strtolower($path);

        foreach ($this->prefixes as $prefix) {
            if ($lower === $prefix || str_starts_with($lower, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
