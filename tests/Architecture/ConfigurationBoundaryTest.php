<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Enforces "only the compiler reads .env and config/*.php" (CORE-002, ADR 0004 D1).
 *
 * The compiler does not exist yet — `PERF-002` writes it — so the allow-list below is
 * empty. That is deliberate: the day the compiler starts reading the environment, this
 * test fails and whoever writes it must add it explicitly, in the same commit, with a
 * reason. An allow-list nobody has to update is an allow-list nobody reviews.
 */
final class ConfigurationBoundaryTest extends TestCase
{
    /**
     * Constructs that read the environment or a configuration directory.
     */
    private const ENVIRONMENT_READS = [
        'getenv(',
        'putenv(',
        '$_ENV',
        '$_SERVER[\'QA_',
        '$_SERVER["QA_',
        'parse_ini_file',
        '.env',
        "'config/",
        '"config/',
    ];

    /**
     * Constructs that read a file or a directory.
     */
    private const FILESYSTEM_READS = [
        'file_get_contents(',
        'file_exists(',
        'is_file(',
        'is_dir(',
        'scandir(',
        'glob(',
        'require ',
        'require_once ',
        'include ',
    ];

    private function projectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $directory): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->projectRoot() . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function stripComments(string $source): string
    {
        $withoutBlocks = preg_replace('#/\*.*?\*/#s', '', $source) ?? $source;

        return preg_replace('#^[ \t]*//.*$#m', '', $withoutBlocks) ?? $withoutBlocks;
    }

    public function testNothingInTheRuntimeReadsTheEnvironment(): void
    {
        $violations = [];

        foreach (['app/Core', 'app/Contracts'] as $directory) {
            foreach ($this->phpFilesIn($directory) as $path) {
                $code = $this->stripComments((string) file_get_contents($path));

                foreach (self::ENVIRONMENT_READS as $forbidden) {
                    if (str_contains($code, $forbidden)) {
                        $violations[] = sprintf('%s reads the environment via %s', $path, $forbidden);
                    }
                }
            }
        }

        self::assertSame([], $violations, "The request path must not read environment variables:\n" . implode("\n", $violations));
    }

    public function testTheConfigurationObjectReadsNoFilesAndNoDirectories(): void
    {
        $code = $this->stripComments(
            (string) file_get_contents($this->projectRoot() . '/app/Core/Config/ImmutableConfig.php')
        );

        foreach (self::FILESYSTEM_READS as $forbidden) {
            self::assertStringNotContainsString($forbidden, $code, 'ImmutableConfig must work from the compiled array only');
        }
    }

    public function testTheConfigurationObjectIsFinal(): void
    {
        $reflection = new \ReflectionClass(\QuestionAnswer\Core\Config\ImmutableConfig::class);

        self::assertTrue($reflection->isFinal(), 'immutability must not be re-openable by a subclass');
        self::assertSame([], $reflection->getProperties(\ReflectionProperty::IS_STATIC), 'no static state');
    }
}
