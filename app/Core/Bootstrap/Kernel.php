<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Bootstrap;

/**
 * The application kernel: the smallest unit that can serve a request.
 *
 * It is constructed from the compiled configuration artifact alone. ADR 0004 D1
 * and D2 require that boot performs no reflection and no directory scan, so the
 * kernel reads exactly one file — `storage/compiled/config.php` — and holds its
 * values as plain arrays. Container, routes, events and templates arrive with
 * their own compiled artifacts in `CORE-004`, `CORE-005` and `CORE-008`.
 *
 * There is no static state on this class. Two kernels in one process are fully
 * independent, which `tests/Unit/Core/Bootstrap/KernelTest.php` asserts rather
 * than assumes.
 */
final class Kernel
{
    /** @var array<string, mixed> */
    private array $config;

    private bool $booted = false;

    /**
     * @param array<string, mixed> $config
     */
    private function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * Build a kernel from the compiled configuration artifact.
     *
     * @throws CompiledArtifactMissing When the artifact is absent or does not return an array.
     */
    public static function fromCompiledArtifacts(string $compiledDirectory): self
    {
        $directory = rtrim($compiledDirectory, '/\\');
        $configFile = $directory . DIRECTORY_SEPARATOR . 'config.php';

        if (!is_file($configFile)) {
            throw new CompiledArtifactMissing(
                sprintf('Compiled configuration is missing at "%s".', $configFile)
            );
        }

        /** @var mixed $config */
        $config = require $configFile;

        if (!is_array($config)) {
            throw new CompiledArtifactMissing(
                sprintf('Compiled configuration at "%s" must return an array.', $configFile)
            );
        }

        /** @var array<string, mixed> $config */
        return new self($config);
    }

    /**
     * Mark the kernel as booted.
     *
     * Boot is where the request-scoped wiring of later tasks will happen; today it
     * only flips the flag, so the entry points can assert ordering.
     */
    public function boot(): void
    {
        $this->booted = true;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * The compiled configuration. Returned by value, so a caller cannot mutate the
     * kernel's copy and leak state into a second boot.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    /**
     * Read one compiled configuration value by dot-separated key.
     */
    public function configValue(string $key, mixed $default = null): mixed
    {
        $value = $this->config;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }
}
