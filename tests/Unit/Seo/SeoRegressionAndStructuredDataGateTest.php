<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the SEO-009 CI regression and structured-data validation gate (`tools/validate_seo.php`):
 * - Sitemap index & gzipped shards validate against sitemaps.org 0.9 XSD
 * - Atom 1.0 feeds validate against RFC 4287
 * - JSON-LD QAPage/BreadcrumbList shape & visible-content parity hold
 * - Open Graph & Markdown deterministic snapshots match
 * - Draft/private content never leaks into any SEO artifact (SEC-D-04)
 * - Fail-closed self-test rejects invalid XSD, DTD/XXE, invalid RFC 4287, and mismatched JSON-LD (SEC-J-01)
 */
#[Group('seo')]
#[Group('release')]
final class SeoRegressionAndStructuredDataGateTest extends TestCase
{
    private string $script;

    protected function setUp(): void
    {
        $this->script = dirname(__DIR__, 3) . '/tools/validate_seo.php';
        self::assertFileExists($this->script);
    }

    public function testSeoValidationGatePassesEndToEnd(): void
    {
        $result = $this->runCli([PHP_BINARY, $this->script]);

        self::assertSame(0, $result['status'], 'SEO gate failed: ' . $result['stderr']);
        self::assertStringContainsString('SEO regression gate passed', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    public function testSeoValidationGateSelfTestFailsClosedOnInvalidArtifacts(): void
    {
        $result = $this->runCli([PHP_BINARY, $this->script, '--self-test']);

        self::assertSame(0, $result['status'], 'SEO self-test failed: ' . $result['stderr']);
        self::assertStringContainsString('SEO validator self-test passed', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    /**
     * @param list<string> $command
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function runCli(array $command): array
    {
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($process);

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
}
