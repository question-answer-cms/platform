<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Enforces ADR 0004 D1 on the boot path: the request entry point must not scan a
 * directory or reflect over a class.
 *
 * The check is deliberately source-level. A runtime assertion would have to
 * instrument the filesystem and would still miss the case this matters for — a scan
 * that happens once and is cached. Reading the source is what `PERF-002`'s boot test
 * can stay independent of.
 */
final class BootPathTest extends TestCase
{
    /**
     * Constructs the boot path may not contain. Each is a directory scan, a
     * reflection probe, or the `class_exists` feature detection the ADR forbids.
     */
    private const FORBIDDEN = [
        'glob(',
        'scandir(',
        'opendir(',
        'readdir(',
        'DirectoryIterator',
        'RecursiveDirectoryIterator',
        'FileSystemIterator',
        'ReflectionClass',
        'ReflectionMethod',
        'ReflectionFunction',
        'ReflectionObject',
        'ReflectionProperty',
        'class_exists(',
        'method_exists(',
    ];

    /**
     * @return list<string>
     */
    private function bootFiles(): array
    {
        return [
            'app/Core/Bootstrap/Kernel.php',
            'app/Core/Bootstrap/CompiledArtifactMissing.php',
            'app/Core/Bootstrap/install-required.php',
            'public/index.php',
            'bin/qa',
        ];
    }

    private function projectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Remove comments so prose describing a forbidden construct does not fail the test.
     */
    private function stripComments(string $source): string
    {
        $withoutBlocks = preg_replace('#/\*.*?\*/#s', '', $source) ?? $source;

        return preg_replace('#^[ \t]*//.*$#m', '', $withoutBlocks) ?? $withoutBlocks;
    }

    public function testEveryBootPathFileExists(): void
    {
        foreach ($this->bootFiles() as $relative) {
            self::assertFileExists($this->projectRoot() . '/' . $relative);
        }
    }

    public function testTheBootPathScansNoDirectoriesAndUsesNoReflection(): void
    {
        foreach ($this->bootFiles() as $relative) {
            $code = $this->stripComments(
                (string) file_get_contents($this->projectRoot() . '/' . $relative)
            );

            foreach (self::FORBIDDEN as $forbidden) {
                self::assertStringNotContainsString(
                    $forbidden,
                    $code,
                    sprintf('%s must not use %s on the boot path (ADR 0004 D1)', $relative, $forbidden)
                );
            }
        }
    }

    public function testTheKernelLoadsExactlyOneCompiledArtifact(): void
    {
        $code = $this->stripComments(
            (string) file_get_contents($this->projectRoot() . '/app/Core/Bootstrap/Kernel.php')
        );

        self::assertSame(1, substr_count($code, 'require $configFile'), 'the kernel reads one artifact');
        self::assertStringNotContainsString('storage/', $code, 'the artifact path is passed in, not hard-coded');
    }
}
