<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Compiler;

use InvalidArgumentException;
use RuntimeException;

/**
 * Writes compiled artifacts atomically.
 *
 * Every artifact is written to a temporary file in the same directory and then renamed over the
 * target. `rename()` within one filesystem is atomic, so a reader either sees the old artifact or
 * the new one — never a half-written file. Writing directly would mean that a deploy interrupted
 * mid-write leaves a truncated PHP file, which the request path would then `require` and fatal on.
 *
 * Names are validated rather than trusted: an artifact name is a file name, and a name carrying a
 * path separator would let a compiler bug write outside the compiled directory.
 */
final class ArtifactWriter
{
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]*\.php$/';

    public function __construct(private readonly string $directory)
    {
    }

    public function path(string $name): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid artifact name.', $name));
        }

        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * @return string The absolute path written.
     */
    public function write(string $name, string $contents): string
    {
        $path = $this->path($name);
        $this->ensureDirectory(dirname($path));

        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Could not write the temporary artifact for "%s".', $name));
        }

        if (!rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException(sprintf('Could not replace the artifact "%s" atomically.', $name));
        }

        return $path;
    }

    public function read(string $name): ?string
    {
        $path = $this->path($name);

        if (!is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return is_string($contents) ? $contents : null;
    }

    public function exists(string $name): bool
    {
        return is_file($this->path($name));
    }

    public function directory(): string
    {
        return $this->directory;
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (!mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Could not create the compiled directory "%s".', $directory));
        }
    }
}
