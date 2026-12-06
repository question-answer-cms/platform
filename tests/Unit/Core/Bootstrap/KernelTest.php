<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Bootstrap;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Bootstrap\CompiledArtifactMissing;
use QuestionAnswer\Core\Bootstrap\Kernel;
use ReflectionClass;

#[CoversClass(Kernel::class)]
#[CoversClass(CompiledArtifactMissing::class)]
final class KernelTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-kernel-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $configFile = $this->directory . '/config.php';

        if (is_file($configFile)) {
            unlink($configFile);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    /**
     * Write a compiled configuration artifact whose body is the given PHP expression.
     */
    private function writeConfig(string $expression): void
    {
        file_put_contents(
            $this->directory . '/config.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . $expression . ";\n"
        );
    }

    public function testBootsFromCompiledConfiguration(): void
    {
        $this->writeConfig("['app' => ['name' => 'QuestionAnswer', 'locale' => 'en']]");

        $kernel = Kernel::fromCompiledArtifacts($this->directory);

        self::assertFalse($kernel->isBooted());

        $kernel->boot();

        self::assertTrue($kernel->isBooted());
        self::assertSame('QuestionAnswer', $kernel->configValue('app.name'));
        self::assertSame('en', $kernel->configValue('app.locale'));
        self::assertSame('fallback', $kernel->configValue('app.missing', 'fallback'));
    }

    public function testMissingArtifactIsAnInstallStateNotAFatalError(): void
    {
        $this->expectException(CompiledArtifactMissing::class);

        Kernel::fromCompiledArtifacts($this->directory);
    }

    public function testArtifactThatDoesNotReturnAnArrayIsRejected(): void
    {
        $this->writeConfig("'not-an-array'");

        $this->expectException(CompiledArtifactMissing::class);

        Kernel::fromCompiledArtifacts($this->directory);
    }

    public function testTwoKernelsInOneProcessBootWithoutSharingState(): void
    {
        $this->writeConfig("['counter' => 1]");
        $first = Kernel::fromCompiledArtifacts($this->directory);
        $first->boot();

        // Mutating the array the first kernel handed out must not reach the kernel itself.
        $leaked = $first->config();
        $leaked['counter'] = 999;

        $this->writeConfig("['counter' => 2]");
        $second = Kernel::fromCompiledArtifacts($this->directory);
        $second->boot();

        self::assertSame(1, $first->configValue('counter'), 'the first kernel keeps its own compiled values');
        self::assertSame(2, $second->configValue('counter'), 'the second boot reads the artifact again');
        self::assertTrue($first->isBooted());
        self::assertTrue($second->isBooted());
    }

    public function testTheKernelHoldsNoStaticState(): void
    {
        $reflection = new ReflectionClass(Kernel::class);

        self::assertSame([], $reflection->getStaticProperties(), 'a static property is shared state between boots');
    }
}
