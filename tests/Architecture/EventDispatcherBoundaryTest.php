<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Events\CompiledEventDispatcher;
use ReflectionClass;

/**
 * Enforces ADR 0004 D1/D2 on the event dispatch hot path: no reflection,
 * no directory scanning, and no static state on CompiledEventDispatcher.
 */
final class EventDispatcherBoundaryTest extends TestCase
{
    private const FORBIDDEN = [
        'ReflectionClass',
        'ReflectionMethod',
        'ReflectionFunction',
        'class_parents(',
        'class_implements(',
        'class_exists(',
        'method_exists(',
        'scandir(',
        'glob(',
    ];

    public function testDispatcherHasNoStaticState(): void
    {
        $reflection = new ReflectionClass(CompiledEventDispatcher::class);

        self::assertSame([], $reflection->getStaticProperties());
    }

    public function testDispatcherUsesNoReflectionOrDirectoryScanning(): void
    {
        $path = dirname(__DIR__, 2) . '/app/Core/Events/CompiledEventDispatcher.php';
        $source = (string) file_get_contents($path);
        $withoutBlocks = preg_replace('#/\*.*?\*/#s', '', $source) ?? $source;
        $code = preg_replace('#^[ \t]*//.*$#m', '', $withoutBlocks) ?? $withoutBlocks;

        foreach (self::FORBIDDEN as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $code,
                sprintf('CompiledEventDispatcher must not use %s on the dispatch path', $forbidden)
            );
        }
    }
}
