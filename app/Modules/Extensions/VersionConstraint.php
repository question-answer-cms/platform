<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Pure PHP 8.5 semantic version constraint evaluator for extension compatibility checks (EXT-001).
 *
 * Supports exact versions, comparison operators (>=, <=, >, <, =), caret (^), tilde (~),
 * space/comma-separated AND conjunctions, and || OR branches without external dependencies.
 */
final class VersionConstraint
{
    private const SEMVER_PATTERN = '/^(\d+)\.(\d+)\.(\d+)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';

    private const TOKEN_PATTERN = '/^(>=|<=|>|<|=|\^|~)?(\d+)(?:\.(\d+))?(?:\.(\d+))?(?:-[0-9A-Za-z.-]+)?$/';

    public static function isValidSemver(string $version): bool
    {
        return preg_match(self::SEMVER_PATTERN, $version) === 1;
    }

    public static function isValid(string $constraint): bool
    {
        $trimmed = trim($constraint);
        if ($trimmed === '' || strlen($trimmed) > 64) {
            return false;
        }

        $orBranches = explode('||', $trimmed);
        foreach ($orBranches as $branch) {
            $tokens = self::splitAndTokens($branch);
            if ($tokens === []) {
                return false;
            }
            foreach ($tokens as $token) {
                if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Evaluate whether $version satisfies $constraint.
     *
     * @throws ManifestRejected When either $version or $constraint is syntactically invalid.
     */
    public static function matches(string $version, string $constraint): bool
    {
        $normalizedVersion = self::normalizeVersion($version);
        if ($normalizedVersion === null) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid semantic version "%s"', $version)
            );
        }

        if (!self::isValid($constraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid version constraint "%s"', $constraint)
            );
        }

        foreach (explode('||', trim($constraint)) as $branch) {
            $tokens = self::splitAndTokens($branch);
            $allMatch = true;

            foreach ($tokens as $token) {
                if (!self::matchesToken($normalizedVersion, $token)) {
                    $allMatch = false;
                    break;
                }
            }

            if ($allMatch) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function splitAndTokens(string $branch): array
    {
        $normalized = str_replace(',', ' ', trim($branch));
        if ($normalized === '') {
            return [];
        }

        $parts = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : $parts;
    }

    private static function normalizeVersion(string $version): ?string
    {
        if (preg_match(self::SEMVER_PATTERN, trim($version), $m) !== 1) {
            return null;
        }

        return $m[1] . '.' . $m[2] . '.' . $m[3];
    }

    private static function matchesToken(string $version, string $token): bool
    {
        if (preg_match(self::TOKEN_PATTERN, $token, $m) !== 1) {
            return false;
        }

        $op = $m[1];
        $major = (int) $m[2];
        $hasMinor = isset($m[3]) && $m[3] !== '';
        $minor = $hasMinor ? (int) $m[3] : 0;
        $hasPatch = isset($m[4]);
        $patch = $hasPatch ? (int) $m[4] : 0;

        $lower = sprintf('%d.%d.%d', $major, $minor, $patch);

        if ($op === '^') {
            if ($major > 0) {
                $upper = sprintf('%d.0.0', $major + 1);
            } elseif ($minor > 0) {
                $upper = sprintf('0.%d.0', $minor + 1);
            } else {
                $upper = sprintf('0.0.%d', $patch + 1);
            }

            return version_compare($version, $lower, '>=') && version_compare($version, $upper, '<');
        }

        if ($op === '~') {
            $upper = $hasPatch
                ? sprintf('%d.%d.0', $major, $minor + 1)
                : sprintf('%d.0.0', $major + 1);

            return version_compare($version, $lower, '>=') && version_compare($version, $upper, '<');
        }

        $comparator = ($op === '' || $op === '=') ? '==' : $op;

        return version_compare($version, $lower, $comparator);
    }
}
