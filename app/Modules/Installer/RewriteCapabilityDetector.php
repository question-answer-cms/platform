<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Probes whether clean URL rewriting is active on the host during installation (INS-004).
 *
 * Fails closed: any non-200 status or unreachable probe disables rewriting so the
 * installation falls back safely to `/index.php/...` URLs.
 */
final class RewriteCapabilityDetector
{
    public const DEFAULT_PROBE_PATH = '/healthz';

    public function __construct(
        private readonly SelfHttpProbe $probe,
    ) {
    }

    /**
     * Probe whether clean (rewritten) URLs are served at the given origin and base path.
     */
    public function isRewriteSupported(
        string $trustedOrigin,
        string $basePath = '',
        string $probePath = self::DEFAULT_PROBE_PATH,
    ): bool {
        $config = new DeploymentUrlConfig($trustedOrigin, $basePath, true);
        $normalizedProbe = self::normalizeProbePath($probePath);
        $status = $this->probe->probeStatus($config->canonicalBaseUrl() . $normalizedProbe);

        return $status === 200;
    }

    /**
     * Build a `DeploymentUrlConfig` with `rewriteEnabled` automatically determined by
     * probing the host, failing closed to `index.php` fallback when rewriting is absent.
     */
    public function detectConfig(
        string $trustedOrigin,
        string $basePath = '',
        string $probePath = self::DEFAULT_PROBE_PATH,
        string $frontController = 'index.php',
    ): DeploymentUrlConfig {
        $rewriteEnabled = $this->isRewriteSupported($trustedOrigin, $basePath, $probePath);

        return new DeploymentUrlConfig(
            origin: $trustedOrigin,
            basePath: $basePath,
            rewriteEnabled: $rewriteEnabled,
            frontController: $frontController,
        );
    }

    private static function normalizeProbePath(string $probePath): string
    {
        $trimmed = trim($probePath);

        if (
            $trimmed === ''
            || $trimmed[0] !== '/'
            || str_contains($trimmed, '\\')
            || str_contains($trimmed, '?')
            || str_contains($trimmed, '#')
            || str_contains($trimmed, "\x7f")
            || preg_match('/[\x00-\x20]/', $trimmed) === 1
        ) {
            throw new InvalidArgumentException('Probe path must be a clean root-relative path.');
        }

        if (str_contains($trimmed, '..') || str_contains($trimmed, '//')) {
            throw new InvalidArgumentException('Probe path must not contain traversal or empty segments.');
        }

        return $trimmed;
    }
}
