<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use InvalidArgumentException;

/**
 * Builds and validates cache keys.
 *
 * A cache key is a contract with the outside world: it decides what a cache hit means. Two pages
 * that differ in locale, theme or visibility must never share a key, which is what the **required
 * dimensions** enforce — a key that omits one is rejected rather than silently producing a cross
 * -audience hit. That failure is the expensive kind: it leaks one visitor's view to another and is
 * only noticed when somebody reports the wrong language.
 *
 * The character set is deliberately narrow. A key reaches a filename in the file adapter, a SQL
 * column and a Redis key, and the narrowest of those is a filename; restricting to
 * `[A-Za-z0-9._:=-]` means no adapter has to escape anything, and no value can traverse a path.
 *
 * A key that would exceed the length limit is not truncated — truncation is how two different keys
 * become the same key. The dimension part is replaced by a hash, which keeps it unique and
 * deterministic.
 */
final class CacheKey
{
    /**
     * Comfortably below every adapter's limit (255 bytes for a filename) while leaving room for an
     * adapter's own prefix and suffix.
     */
    public const MAX_LENGTH = 200;

    /**
     * Longest namespace kept verbatim in a hashed key; beyond this the namespace is digested too.
     */
    public const MAX_NAMESPACE_LENGTH = 80;

    /**
     * Dimensions a cache key must carry. `representation` is optional because it only matters to
     * the representations that have alternatives.
     *
     * @var list<string>
     */
    public const REQUIRED_DIMENSIONS = ['locale', 'theme', 'visibility'];

    public const ALLOWED_PATTERN = '/^[A-Za-z0-9._:=-]+$/';

    /**
     * @param array<string, string> $dimensions Dimension name to value, for example
     *                                          ['locale' => 'en', 'theme' => 'default', 'visibility' => 'public'].
     * @param list<string>          $required   Dimensions that must be present and non-empty.
     *
     * @throws InvalidArgumentException When the namespace, a dimension name or value, or a required
     *                                  dimension is missing or invalid.
     */
    public static function build(
        string $namespace,
        array $dimensions,
        array $required = self::REQUIRED_DIMENSIONS,
    ): string {
        self::assertSegment('namespace', $namespace);

        if ($dimensions === []) {
            throw new InvalidArgumentException('A cache key needs at least one dimension.');
        }

        foreach ($dimensions as $name => $value) {
            self::assertSegment('dimension name', $name);
            self::assertSegment('dimension value for "' . $name . '"', $value);
        }

        foreach ($required as $name) {
            if (!array_key_exists($name, $dimensions) || $dimensions[$name] === '') {
                throw new InvalidArgumentException(sprintf(
                    'The cache key is missing the required dimension "%s"; a key without it can serve one audience another audience\'s page.',
                    $name
                ));
            }
        }

        // Sorted so that the same dimensions always produce the same key regardless of call order.
        ksort($dimensions);

        $parts = [];

        foreach ($dimensions as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        $key = $namespace . ':' . implode(':', $parts);

        if (strlen($key) <= self::MAX_LENGTH) {
            return $key;
        }

        // Hashing must not itself overflow the limit, so an over-long namespace is replaced by a
        // short digest of it first: a 200-character namespace plus a 64-character hash would still
        // be too long, and truncating either would let two keys collide.
        $prefix = strlen($namespace) <= self::MAX_NAMESPACE_LENGTH
            ? $namespace
            : 'ns-' . substr(hash('sha256', $namespace), 0, 16);

        return $prefix . ':h:' . self::hash($namespace, $dimensions);
    }

    /**
     * True when a key satisfies the rules an adapter may rely on.
     */
    public static function isValid(string $key): bool
    {
        return $key !== ''
            && strlen($key) <= self::MAX_LENGTH
            && preg_match(self::ALLOWED_PATTERN, $key) === 1;
    }

    /**
     * @throws InvalidArgumentException When the key would not be safe in every adapter.
     */
    public static function assertValid(string $key): void
    {
        if (!self::isValid($key)) {
            throw new InvalidArgumentException(sprintf(
                'The cache key is invalid: it must be 1 to %d characters from [A-Za-z0-9._:=-].',
                self::MAX_LENGTH
            ));
        }
    }

    /**
     * @param array<string, string> $dimensions
     */
    private static function hash(string $namespace, array $dimensions): string
    {
        $material = $namespace;

        foreach ($dimensions as $name => $value) {
            $material .= "\0" . $name . '=' . $value;
        }

        return 'h:' . hash('sha256', $material);
    }

    private static function assertSegment(string $what, string $value): void
    {
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('A cache key %s must not be empty.', $what));
        }

        if (preg_match(self::ALLOWED_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The cache key %s contains characters outside [A-Za-z0-9._:=-].',
                $what
            ));
        }
    }
}
