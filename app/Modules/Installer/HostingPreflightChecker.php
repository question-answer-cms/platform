<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Verifies shared-hosting feasibility and private-path isolation before installation (INS-001).
 *
 * Checks:
 * - PHP >= 8.5.0
 * - Required extensions: pdo_mysql, sodium, openssl, mbstring
 * - Optional extensions: intl, zip, curl, apcu, gd (warn only)
 * - Memory limit >= 128 MB (or unlimited -1)
 * - Writable private storage directory
 * - Self-HTTP probe confirming storage/, config/, and .env do not answer publicly over HTTP
 */
final class HostingPreflightChecker
{
    public const MIN_PHP_VERSION = '8.5.0';
    public const MIN_MEMORY_BYTES = 134217728; // 128 MB

    /**
     * @var list<string>
     */
    public const REQUIRED_EXTENSIONS = ['pdo_mysql', 'sodium', 'openssl', 'mbstring'];

    /**
     * @var array<string, string>
     */
    public const OPTIONAL_EXTENSIONS = [
        'intl' => 'ICU pluralization and locale-aware sorting degrade to fallback formatting.',
        'zip' => 'Browser extension and release ZIP extraction require ext-zip.',
        'curl' => 'Outbound HTTP transport falls back to PHP streams.',
        'apcu' => 'In-memory cache acceleration unavailable; file cache will be used.',
        'gd' => 'Dynamic social card generation falls back to the static default image.',
    ];

    /**
     * @var array<string, string>
     */
    public const PRIVATE_PATHS = [
        'storage' => '/storage/',
        'config' => '/config/',
        'env' => '/.env',
    ];

    public function __construct(
        private readonly HostEnvironment $env = new RuntimeHostEnvironment(),
        private readonly SelfHttpProbe $probe = new StreamSelfHttpProbe(),
    ) {
    }

    /**
     * Run all hosting feasibility and private-path checks.
     *
     * @param string      $storagePath Absolute path to private storage/ directory.
     * @param string|null $baseUrl     Public base URL of this installation (e.g. "https://qa.example") for HTTP self-probes.
     */
    public function check(string $storagePath, ?string $baseUrl = null): PreflightReport
    {
        $checks = [];
        $checks[] = $this->checkPhpVersion();

        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $checks[] = $this->checkRequiredExtension($ext);
        }

        foreach (self::OPTIONAL_EXTENSIONS as $ext => $degradedNote) {
            $checks[] = $this->checkOptionalExtension($ext, $degradedNote);
        }

        $checks[] = $this->checkMemoryLimit();
        $checks[] = $this->checkStorageWritable($storagePath);

        foreach ($this->checkPrivatePaths($baseUrl) as $pathCheck) {
            $checks[] = $pathCheck;
        }

        return new PreflightReport($checks);
    }

    private function checkPhpVersion(): PreflightCheckResult
    {
        $actual = $this->env->phpVersion();
        $ok = version_compare($actual, self::MIN_PHP_VERSION, '>=');

        return new PreflightCheckResult(
            id: 'php_version',
            label: 'PHP version',
            status: $ok ? PreflightCheckResult::STATUS_PASS : PreflightCheckResult::STATUS_FAIL,
            blocking: !$ok,
            detail: $ok
                ? sprintf('PHP %s meets minimum %s.', $actual, self::MIN_PHP_VERSION)
                : sprintf('PHP %s is below minimum required %s.', $actual, self::MIN_PHP_VERSION),
            remediation: $ok ? null : 'Upgrade the hosting PHP runtime to PHP 8.5.0 or newer.',
        );
    }

    private function checkRequiredExtension(string $ext): PreflightCheckResult
    {
        $loaded = $this->env->hasExtension($ext);

        return new PreflightCheckResult(
            id: 'ext_' . $ext,
            label: sprintf('Required extension: %s', $ext),
            status: $loaded ? PreflightCheckResult::STATUS_PASS : PreflightCheckResult::STATUS_FAIL,
            blocking: !$loaded,
            detail: $loaded
                ? sprintf('Extension "%s" is loaded.', $ext)
                : sprintf('Required PHP extension "%s" is missing.', $ext),
            remediation: $loaded
                ? null
                : sprintf('Enable PHP extension "%s" in php.ini or your hosting control panel.', $ext),
        );
    }

    private function checkOptionalExtension(string $ext, string $degradedNote): PreflightCheckResult
    {
        $loaded = $this->env->hasExtension($ext);

        return new PreflightCheckResult(
            id: 'ext_' . $ext,
            label: sprintf('Optional extension: %s', $ext),
            status: $loaded ? PreflightCheckResult::STATUS_PASS : PreflightCheckResult::STATUS_WARN,
            blocking: false,
            detail: $loaded
                ? sprintf('Optional extension "%s" is loaded.', $ext)
                : sprintf('Optional extension "%s" is not loaded. %s', $ext, $degradedNote),
            remediation: $loaded
                ? null
                : sprintf('Enable PHP extension "%s" to unlock full functionality.', $ext),
        );
    }

    private function checkMemoryLimit(): PreflightCheckResult
    {
        $bytes = $this->env->memoryLimitBytes();
        $ok = $bytes === -1 || $bytes >= self::MIN_MEMORY_BYTES;
        $label = $bytes === -1 ? 'unlimited' : sprintf('%d MB', (int) floor($bytes / 1048576));

        return new PreflightCheckResult(
            id: 'memory_limit',
            label: 'PHP memory_limit',
            status: $ok ? PreflightCheckResult::STATUS_PASS : PreflightCheckResult::STATUS_FAIL,
            blocking: !$ok,
            detail: $ok
                ? sprintf('memory_limit (%s) meets the 128 MB minimum.', $label)
                : sprintf('memory_limit (%s) is below the required 128 MB minimum.', $label),
            remediation: $ok ? null : 'Set memory_limit = 128M (or higher) in php.ini or .user.ini.',
        );
    }

    private function checkStorageWritable(string $storagePath): PreflightCheckResult
    {
        $writable = $this->env->isDirectoryWritable($storagePath);

        return new PreflightCheckResult(
            id: 'storage_writable',
            label: 'Writable private storage',
            status: $writable ? PreflightCheckResult::STATUS_PASS : PreflightCheckResult::STATUS_FAIL,
            blocking: !$writable,
            detail: $writable
                ? 'Private storage directory is writable.'
                : 'Private storage directory is not writable by PHP.',
            remediation: $writable
                ? null
                : 'Ensure storage/ exists outside public/ and grant write permissions (e.g. chmod 0750 storage) to the PHP user.',
        );
    }

    /**
     * @return list<PreflightCheckResult>
     */
    private function checkPrivatePaths(?string $baseUrl): array
    {
        $cleanBase = $baseUrl !== null ? rtrim(trim($baseUrl), '/') : '';
        $results = [];

        if ($cleanBase === '') {
            foreach (self::PRIVATE_PATHS as $key => $relPath) {
                $results[] = new PreflightCheckResult(
                    id: 'private_path_' . $key,
                    label: sprintf('Private path HTTP check: %s', $relPath),
                    status: PreflightCheckResult::STATUS_WARN,
                    blocking: false,
                    detail: sprintf('HTTP self-probe skipped for %s (no base URL supplied).', $relPath),
                    remediation: 'Re-run with --url=https://your-site.example or open the browser preflight page to verify private paths are not web-accessible.',
                );
            }

            return $results;
        }

        foreach (self::PRIVATE_PATHS as $key => $relPath) {
            $probeUrl = $cleanBase . $relPath;
            $status = $this->probe->probeStatus($probeUrl);
            $protected = $status === 0 || $status === 403 || $status === 404 || $status === 410;

            $results[] = new PreflightCheckResult(
                id: 'private_path_' . $key,
                label: sprintf('Private path isolation: %s', $relPath),
                status: $protected ? PreflightCheckResult::STATUS_PASS : PreflightCheckResult::STATUS_FAIL,
                blocking: !$protected,
                detail: $protected
                    ? sprintf('%s is not publicly readable over HTTP (status %d).', $relPath, $status)
                    : sprintf('SECURITY BLOCK: %s answered over HTTP with status %d.', $relPath, $status),
                remediation: $protected
                    ? null
                    : sprintf(
                        'Point your web server DocumentRoot to public/ so %s is outside the web root, or add an Apache/Nginx deny rule blocking %s before retrying installation.',
                        $relPath,
                        $relPath,
                    ),
            );
        }

        return $results;
    }
}
