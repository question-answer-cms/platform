<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Config;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Config\ConfigRepository;

/**
 * Immutable configuration over the compiled artifact array.
 *
 * The request path receives values that were merged and validated before deployment;
 * nothing here opens a file, reads an environment variable or scans a directory. That
 * is the whole point of compiling configuration (ADR 0004 D1), and
 * `tests/Architecture/ConfigurationBoundaryTest.php` fails the build if this class
 * ever grows a filesystem or environment read.
 *
 * Typed getters are strict on purpose: a string "1" is not an int, and "true" is not
 * a bool. Silently coercing is how a production flag ends up enabled because someone
 * wrote `QA_DEBUG=true` and the cast of a non-empty string is always true.
 *
 * Failure messages name the key and the expected type, never the value: a mistyped
 * key is likely to be a secret (an SMTP password, a signing key), and an exception
 * message reaches logs and error pages.
 */
final class ImmutableConfig implements ConfigRepository
{
    /**
     * @var array<string, mixed>
     */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public function has(string $key): bool
    {
        $value = $this->values;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return false;
            }

            $value = $value[$segment];
        }

        return true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public function string(string $key): string
    {
        if (!$this->has($key)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" is missing.', $key));
        }

        $value = $this->get($key);

        if (!is_string($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration key "%s" must be a string, %s given.', $key, get_debug_type($value))
            );
        }

        return $value;
    }

    public function int(string $key): int
    {
        if (!$this->has($key)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" is missing.', $key));
        }

        $value = $this->get($key);

        if (!is_int($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration key "%s" must be an integer, %s given.', $key, get_debug_type($value))
            );
        }

        return $value;
    }

    public function bool(string $key): bool
    {
        if (!$this->has($key)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" is missing.', $key));
        }

        $value = $this->get($key);

        if (!is_bool($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration key "%s" must be a boolean, %s given.', $key, get_debug_type($value))
            );
        }

        return $value;
    }
}
