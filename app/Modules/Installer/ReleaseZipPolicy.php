<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Authoritative inclusion/exclusion policy for production release ZIP archives (INS-006).
 *
 * Ensures release archives contain production dependencies, compiled artifacts, and a
 * classmap-authoritative autoloader while excluding tests, maintainer tools, CI configs,
 * and development/secret files.
 */
final class ReleaseZipPolicy
{
    /**
     * @var list<string>
     */
    public const REQUIRED_ENTRIES = [
        'composer.json',
        'vendor/autoload.php',
        'vendor/composer/autoload_classmap.php',
    ];

    /**
     * @var list<string>
     */
    public const REQUIRED_PREFIXES = [
        'app/',
        'public/',
        'storage/compiled/',
    ];

    /**
     * @var list<string>
     */
    public const FORBIDDEN_PREFIXES = [
        'tests/',
        'tools/',
        'specs/',
        'backlog/',
        '.git/',
        '.github/',
        'vendor/phpunit/',
        'vendor/phpstan/',
        'vendor/squizlabs/',
        'node_modules/',
    ];

    /**
     * @var list<string>
     */
    public const FORBIDDEN_EXACT_PATHS = [
        '.env',
        '.env.local',
        'phpunit.xml',
        'phpunit.xml.dist',
        'phpstan.neon',
        'phpstan.neon.dist',
        'phpcs.xml',
        'phpcs.xml.dist',
        'storage/setup-token.txt',
        'storage/setup-state.json',
        'storage/install.lock',
        'storage/installed.lock',
    ];

    public static function normalizePath(string $relativePath): string
    {
        $normalized = str_replace(chr(92), '/', $relativePath);

        return ltrim($normalized, '/');
    }

    public static function isForbiddenPath(string $relativePath): bool
    {
        $path = self::normalizePath($relativePath);

        if ($path === '' || str_contains($path, '..')) {
            return true;
        }

        if (in_array($path, self::FORBIDDEN_EXACT_PATHS, true)) {
            return true;
        }

        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix) || $path === rtrim($prefix, '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Audit a list of relative ZIP entry paths against production release policy.
     *
     * @param list<string> $entries
     *
     * @return list<string> Policy violation messages (empty when compliant).
     */
    public static function auditEntries(array $entries): array
    {
        $normalized = array_map(self::normalizePath(...), $entries);
        $entrySet = array_flip($normalized);
        $violations = [];

        foreach ($normalized as $path) {
            if (self::isForbiddenPath($path)) {
                $violations[] = sprintf('Forbidden development or private file in release ZIP: "%s".', $path);
            }
        }

        foreach (self::REQUIRED_ENTRIES as $required) {
            if (!isset($entrySet[$required])) {
                $violations[] = sprintf('Missing required production file in release ZIP: "%s".', $required);
            }
        }

        foreach (self::REQUIRED_PREFIXES as $prefix) {
            $found = false;

            foreach ($normalized as $path) {
                if (str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $violations[] = sprintf('Missing required directory content under "%s" in release ZIP.', $prefix);
            }
        }

        return $violations;
    }
}
