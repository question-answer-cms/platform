<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Logging;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Logging\DebugMode;
use QuestionAnswer\Core\Logging\DebugToolbar;
use QuestionAnswer\Core\Logging\RequestProfiler;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Database\InMemoryQueryProfiler;

#[CoversClass(DebugMode::class)]
#[CoversClass(RequestProfiler::class)]
#[CoversClass(DebugToolbar::class)]
final class DebugToolbarTest extends TestCase
{
    private function profiler(): RequestProfiler
    {
        return new RequestProfiler(new InMemoryQueryProfiler());
    }

    /**
     * @param array<string, string> $headers
     */
    private function html(array $headers = ['Content-Type' => 'text/html; charset=utf-8']): Response
    {
        return new Response(200, '<html><body>page</body></html>', $headers);
    }

    public function testDebugIsOffWhenItIsNotConfigured(): void
    {
        self::assertFalse(DebugMode::resolve(false, 'local')->isEnabled());
    }

    public function testDebugIsOnOutsideProductionWhenConfigured(): void
    {
        self::assertTrue(DebugMode::resolve(true, 'local')->isEnabled());
        self::assertTrue(DebugMode::resolve(true, 'staging')->isEnabled());
    }

    public function testDebugIsRefusedInProductionEvenWhenConfigured(): void
    {
        $mode = DebugMode::resolve(true, 'production');

        self::assertFalse($mode->isEnabled(), 'the toolbar must not be one config flag away from a public leak');
        self::assertTrue($mode->isProduction());
        self::assertStringContainsString('refused in production', (string) $mode->reason());
    }

    public function testTheProductionCheckIsCaseAndWhitespaceInsensitive(): void
    {
        self::assertFalse(DebugMode::resolve(true, '  PRODUCTION ')->isEnabled());
    }

    public function testAStageIsTimed(): void
    {
        $profiler = $this->profiler();

        $profiler->stage('boot', static function (): void {
            usleep(2000);
        });

        $timings = $profiler->timings();

        self::assertArrayHasKey('boot', $timings);
        self::assertGreaterThanOrEqual(1.0, $timings['boot']);
    }

    public function testAStageStillRunningIsReportedToNow(): void
    {
        $profiler = $this->profiler();
        $profiler->start('render');
        usleep(1000);

        self::assertArrayHasKey('render', $profiler->timings());
        self::assertGreaterThan(0.0, $profiler->timings()['render']);
    }

    public function testStoppingAnUnstartedStageIsIgnored(): void
    {
        $profiler = $this->profiler();
        $profiler->stop('never-started');

        self::assertSame([], $profiler->timings());
    }

    public function testQueriesAreReported(): void
    {
        $profiler = $this->profiler();

        self::assertSame(0, $profiler->queryCount());

        $profiler->stage('db', static function (): void {
        });

        self::assertGreaterThan(0.0, $profiler->totalMs());
    }

    public function testTheServerTimingHeaderCarriesStagesAndTotals(): void
    {
        $profiler = $this->profiler();
        $profiler->stage('boot', static function (): void {
        });

        $header = $profiler->serverTiming();

        self::assertStringContainsString('boot;dur=', $header);
        self::assertStringContainsString('db;dur=', $header);
        self::assertStringContainsString('total;dur=', $header);
    }

    public function testAStageNameThatIsNotAValidTokenIsNormalised(): void
    {
        $profiler = $this->profiler();
        $profiler->stage('bad name;with,syntax', static function (): void {
        });

        $header = $profiler->serverTiming();

        self::assertStringContainsString('bad_name_with_syntax;dur=', $header);
        self::assertStringNotContainsString('bad name', $header);
    }

    public function testNoTimingHeaderIsSentInProduction(): void
    {
        $toolbar = new DebugToolbar(DebugMode::resolve(true, 'production'));
        $response = $toolbar->inject($this->html(), $this->profiler());

        self::assertArrayNotHasKey(DebugToolbar::HEADER, $response->headers);
        self::assertStringNotContainsString('qa-debug-toolbar', $response->body);
    }

    public function testNoToolbarIsInjectedWhenDebugIsOff(): void
    {
        $toolbar = new DebugToolbar(DebugMode::resolve(false, 'local'));
        $response = $toolbar->inject($this->html(), $this->profiler());

        self::assertStringNotContainsString('qa-debug-toolbar', $response->body);
        self::assertSame('<html><body>page</body></html>', $response->body);
    }

    public function testTheToolbarIsInjectedOutsideProduction(): void
    {
        $toolbar = new DebugToolbar(DebugMode::resolve(true, 'local'));
        $response = $toolbar->inject($this->html(), $this->profiler());

        self::assertStringContainsString('qa-debug-toolbar', $response->body);
        self::assertStringContainsString('Debug toolbar', $response->body);
        self::assertStringStartsWith('<html><body>page</body></html>', $response->body);
        self::assertArrayHasKey(DebugToolbar::HEADER, $response->headers);
    }

    public function testTheToolbarShowsTimingsQueriesAndMemory(): void
    {
        $profiler = $this->profiler();
        $profiler->stage('boot', static function (): void {
        });

        $body = (new DebugToolbar(DebugMode::resolve(true, 'local')))->render($profiler);

        self::assertStringContainsString('boot', $body);
        self::assertStringContainsString('db queries', $body);
        self::assertStringContainsString('memory peak', $body);
        self::assertMatchesRegularExpression('/(KiB|MiB)/', $body, 'memory is rendered with a unit');
    }

    public function testJsonResponsesGetTheHeaderButNoMarkup(): void
    {
        $toolbar = new DebugToolbar(DebugMode::resolve(true, 'local'));

        $response = $toolbar->inject(
            new Response(200, '{"ok":true}', ['Content-Type' => 'application/json']),
            $this->profiler()
        );

        self::assertSame('{"ok":true}', $response->body, 'appending markup to JSON would corrupt it');
        self::assertArrayHasKey(DebugToolbar::HEADER, $response->headers);
    }

    public function testAResponseWithNoContentTypeIsLeftAlone(): void
    {
        $toolbar = new DebugToolbar(DebugMode::resolve(true, 'local'));

        $response = $toolbar->inject(new Response(200, 'binary-ish'), $this->profiler());

        self::assertSame('binary-ish', $response->body);
        self::assertArrayHasKey(DebugToolbar::HEADER, $response->headers);
    }

    public function testStageNamesAreEscapedInTheMarkup(): void
    {
        $profiler = $this->profiler();
        $profiler->stage('<script>alert(1)</script>', static function (): void {
        });

        $body = (new DebugToolbar(DebugMode::resolve(true, 'local')))->render($profiler);

        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
    }

    public function testResetClearsTimings(): void
    {
        $profiler = $this->profiler();
        $profiler->stage('boot', static function (): void {
        });
        $profiler->reset();

        self::assertSame([], $profiler->timings());
    }
}
