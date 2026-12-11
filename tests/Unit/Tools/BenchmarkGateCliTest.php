<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The gate is a CLI tool outside the autoloaded source tree, so it is exercised through its real
 * entry point — which is also the contract CI depends on: exit 0 for pass, 1 for a regression, 2 for
 * a usage error.
 *
 * Deliberately done as a subprocess rather than by including the class: it keeps the test honest
 * about how the gate is actually invoked, and it keeps the static analysis configuration unchanged
 * instead of widening it to the tools directory for one file.
 *
 * @coversNothing
 */
final class BenchmarkGateCliTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-gate-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     * @param array<string, mixed>       $environment
     *
     * @return string Path to the written report.
     */
    private function report(string $name, array $scenarios, array $environment = ['php' => '8.5.12', 'os' => 'Linux', 'cpu_count' => 2]): string
    {
        $path = $this->directory . '/' . $name . '.json';
        file_put_contents($path, json_encode(['environment' => $environment, 'scenarios' => $scenarios], JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function scenario(string $name = 'page', array $overrides = []): array
    {
        return $overrides + [
            'name' => $name,
            'p50_ms' => 0.1,
            'p95_ms' => 0.2,
            'p99_ms' => 0.3,
            'queries' => 0,
            'bytes' => 1024,
        ];
    }

    /**
     * @param list<string> $extra
     *
     * @return array{code: int, output: string}
     */
    private function runGate(string $baseline, string $current, array $extra = []): array
    {
        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/tools/benchmark_gate.php')
            . ' --baseline=' . escapeshellarg($baseline)
            . ' --current=' . escapeshellarg($current);

        foreach ($extra as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $command .= ' 2>&1';

        $output = [];
        $code = 0;
        exec($command, $output, $code);

        return ['code' => $code, 'output' => implode("\n", $output)];
    }

    public function testAnIdenticalRunPasses(): void
    {
        $report = $this->report('base', [$this->scenario()]);
        $result = $this->runGate($report, $report);

        self::assertSame(0, $result['code'], $result['output']);
        self::assertStringContainsString('benchmark gate: passed', $result['output']);
    }

    public function testAnIncreasedQueryCountFails(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['queries' => 3])]);
        $current = $this->report('run', [$this->scenario('page', ['queries' => 5])]);

        $result = $this->runGate($baseline, $current);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('query count rose from 3 to 5', $result['output']);
    }

    public function testAByteIncreaseBeyondToleranceFails(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['bytes' => 1000])]);
        $current = $this->report('run', [$this->scenario('page', ['bytes' => 1200])]);

        self::assertSame(1, $this->runGate($baseline, $current)['code']);
    }

    public function testAByteIncreaseWithinTolerancePasses(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['bytes' => 1000])]);
        $current = $this->report('run', [$this->scenario('page', ['bytes' => 1030])]);

        self::assertSame(0, $this->runGate($baseline, $current)['code']);
    }

    public function testAMissingScenarioFails(): void
    {
        $baseline = $this->report('base', [$this->scenario('cache.read'), $this->scenario('route.match')]);
        $current = $this->report('run', [$this->scenario('cache.read')]);

        $result = $this->runGate($baseline, $current);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('route.match', $result['output']);
    }

    public function testTimingsAreIgnoredWithoutTheFlag(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['p95_ms' => 0.2])]);
        $current = $this->report('run', [$this->scenario('page', ['p95_ms' => 9.9])]);

        self::assertSame(0, $this->runGate($baseline, $current)['code']);
    }

    public function testATimingRegressionFailsOnAMatchingEnvironmentWithTheFlag(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['p95_ms' => 1.0])]);
        $current = $this->report('run', [$this->scenario('page', ['p95_ms' => 2.0])]);

        $result = $this->runGate($baseline, $current, ['--timings']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('p95 rose', $result['output']);
    }

    public function testTimingsAreSkippedOnADifferentEnvironmentWithANote(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['p95_ms' => 1.0])], ['php' => '8.5.12', 'os' => 'Windows', 'cpu_count' => 1]);
        $current = $this->report('run', [$this->scenario('page', ['p95_ms' => 9.0])], ['php' => '8.5.12', 'os' => 'Linux', 'cpu_count' => 2]);

        $result = $this->runGate($baseline, $current, ['--timings']);

        self::assertSame(0, $result['code']);
        self::assertStringContainsString('timings not compared', $result['output']);
    }

    public function testTheTolerancesAreConfigurable(): void
    {
        $baseline = $this->report('base', [$this->scenario('page', ['p95_ms' => 1.0])]);
        $current = $this->report('run', [$this->scenario('page', ['p95_ms' => 1.1])]);

        self::assertSame(1, $this->runGate($baseline, $current, ['--timings', '--timing-tolerance=0.01'])['code']);
        self::assertSame(0, $this->runGate($baseline, $current, ['--timings', '--timing-tolerance=0.5'])['code']);
    }

    public function testAMissingFileIsAUsageError(): void
    {
        $report = $this->report('base', [$this->scenario()]);

        $result = $this->runGate($report, $this->directory . '/absent.json');

        self::assertSame(2, $result['code']);
        self::assertStringContainsString('missing report', $result['output']);
    }

    public function testMissingArgumentsAreAUsageError(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(dirname(__DIR__, 3) . '/tools/benchmark_gate.php') . ' 2>&1';

        $output = [];
        $code = 0;
        exec($command, $output, $code);

        self::assertSame(2, $code);
        self::assertStringContainsString('Usage:', implode("\n", $output));
    }

    public function testTheCommittedBaselinePassesItsOwnGate(): void
    {
        $baseline = dirname(__DIR__, 3) . '/benchmarks/baseline.json';

        self::assertFileExists($baseline, 'the baseline must be committed');

        $result = $this->runGate($baseline, $baseline);

        self::assertSame(0, $result['code'], $result['output']);
    }
}
