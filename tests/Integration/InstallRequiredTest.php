<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The entry points, run as child processes, because the behaviour under test is
 * process-level: an uninstalled application must exit non-zero and explain itself
 * rather than emit a fatal error.
 */
final class InstallRequiredTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);

        if (is_file($this->root . '/storage/compiled/config.php')) {
            self::markTestSkipped('This checkout has compiled artifacts, so the install-required path does not apply.');
        }
    }

    /**
     * @param list<string> $command
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function runEntryPoint(array $command): array
    {
        $pipes = [];
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $process = proc_open($command, $descriptors, $pipes, $this->root);
        self::assertIsResource($process, 'the entry point could not be started');

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'status' => proc_close($process),
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    public function testFrontControllerServesTheInstallPageInsteadOfAFatalError(): void
    {
        $result = $this->runEntryPoint([PHP_BINARY, $this->root . '/public/index.php']);

        self::assertSame(1, $result['status'], 'an uninstalled application must not exit successfully');
        self::assertStringContainsString('QuestionAnswer is not installed', $result['stdout']);
        self::assertStringContainsString('noindex', $result['stdout'], 'the install page must not be indexed');
        self::assertSame('', $result['stderr'], 'no PHP warning or fatal error reaches stderr');
    }

    public function testTheInstallPageDisclosesNoServerPath(): void
    {
        $result = $this->runEntryPoint([PHP_BINARY, $this->root . '/public/index.php']);

        // The exception names the absolute artifact path for CLI diagnostics. That must
        // never reach an anonymous visitor, who would learn the account directory.
        self::assertStringNotContainsString($this->root, $result['stdout']);
        self::assertStringNotContainsString('config.php', $result['stdout']);
        self::assertStringContainsString(
            'Compiled configuration artifacts are missing or invalid.',
            $result['stdout'],
            'the page keeps a generic explanation'
        );
    }

    public function testCliEntryPointFailsWithAMessageOnStderr(): void
    {
        $result = $this->runEntryPoint([PHP_BINARY, $this->root . '/bin/qa']);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('not installed', $result['stderr']);
        self::assertSame('', $result['stdout'], 'a CLI failure writes nothing to stdout');
    }

    public function testTheCliKeepsTheDetailedPathThePageHides(): void
    {
        $result = $this->runEntryPoint([PHP_BINARY, $this->root . '/bin/qa']);

        // The other half of the disclosure split: the operator's channel keeps the path.
        self::assertStringContainsString('storage', $result['stderr']);
        self::assertStringContainsString('config.php', $result['stderr']);
    }
}
