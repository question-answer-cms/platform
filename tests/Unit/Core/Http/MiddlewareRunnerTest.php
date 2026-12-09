<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Http\MiddlewareRunner;
use RuntimeException;

#[CoversClass(MiddlewareRunner::class)]
final class MiddlewareRunnerTest extends TestCase
{
    private function recorderMiddleware(Recorder $recorder, string $stage): Middleware
    {
        return new class ($recorder, $stage) implements Middleware {
            public function __construct(
                private readonly Recorder $recorder,
                private readonly string $stage,
            ) {
            }

            public function process(Request $request, callable $next): Response
            {
                $this->recorder->log[] = $this->stage;

                return $next($request);
            }
        };
    }

    /**
     * @return array<string, list<array{stage: string, middleware: Middleware}>>
     */
    private function fullStack(Recorder $recorder): array
    {
        $stack = [];

        foreach (MiddlewareRunner::STAGES as $stage) {
            $stack[] = ['stage' => $stage, 'middleware' => $this->recorderMiddleware($recorder, $stage)];
        }

        return [
            'web' => $stack,
            'public-artifact' => $stack,
            'api' => $stack,
            'mcp' => $stack,
            'admin' => $stack,
            'installer' => $stack,
        ];
    }

    private function runner(Recorder $recorder): MiddlewareRunner
    {
        return new MiddlewareRunner(
            $this->fullStack($recorder),
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500, 'error: ' . $e->getMessage())
        );
    }

    private function request(): Request
    {
        return new Request(method: 'GET', path: '/');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routeGroups(): iterable
    {
        foreach (MiddlewareRunner::GROUPS as $group) {
            yield $group => [$group];
        }
    }

    #[DataProvider('routeGroups')]
    public function testEveryRouteGroupRunsTheStagesInTheDocumentedOrder(string $group): void
    {
        $recorder = new Recorder();
        $runner = $this->runner($recorder);

        $response = $runner->run($this->request(), $group, static fn (Request $r): Response => new Response(200, 'ok'));

        self::assertSame(200, $response->status);
        self::assertSame(MiddlewareRunner::STAGES, $recorder->log, 'outer to inner, exactly as ADR 0004 D4 fixes it');
    }

    public function testAMiddlewareCanShortCircuitTheChain(): void
    {
        $recorder = new Recorder();
        $shortCircuit = new class implements Middleware {
            public function process(Request $request, callable $next): Response
            {
                return new Response(418, 'teapot');
            }
        };

        $runner = new MiddlewareRunner(
            ['web' => [
                ['stage' => 'request-id-timing', 'middleware' => $this->recorderMiddleware($recorder, 'request-id-timing')],
                ['stage' => 'error-handler', 'middleware' => $shortCircuit],
                ['stage' => 'security-headers', 'middleware' => $this->recorderMiddleware($recorder, 'security-headers')],
            ]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );

        $terminalRan = false;
        $response = $runner->run($this->request(), 'web', static function (Request $r) use (&$terminalRan): Response {
            $terminalRan = true;

            return new Response(200);
        });

        self::assertSame(418, $response->status);
        self::assertSame(['request-id-timing'], $recorder->log, 'nothing after the short-circuit ran');
        self::assertFalse($terminalRan);
    }

    public function testAnExceptionFromAMiddlewareReachesTheErrorHandler(): void
    {
        $handlerSaw = [];
        $throwing = new class implements Middleware {
            public function process(Request $request, callable $next): Response
            {
                throw new RuntimeException('handler blew up');
            }
        };

        $runner = new MiddlewareRunner(
            ['api' => [
                ['stage' => 'request-id-timing', 'middleware' => new class implements Middleware {
                    public function process(Request $request, callable $next): Response
                    {
                        return $next($request);
                    }
                }],
                ['stage' => 'error-handler', 'middleware' => new class implements Middleware {
                    public function process(Request $request, callable $next): Response
                    {
                        return $next($request);
                    }
                }],
                ['stage' => 'security-headers', 'middleware' => $throwing],
            ]],
            static function (\Throwable $e, Request $r, string $g) use (&$handlerSaw): Response {
                $handlerSaw = ['message' => $e->getMessage(), 'group' => $g];

                return new Response(503);
            }
        );

        $response = $runner->run($this->request(), 'api', static fn (Request $r): Response => new Response(200));

        self::assertSame(503, $response->status);
        self::assertSame(['message' => 'handler blew up', 'group' => 'api'], $handlerSaw);
    }

    public function testAnExceptionFromTheOutermostStageAlsoReachesTheErrorHandler(): void
    {
        // ErrorHandlerMiddleware is stage 2, so it cannot see a failure in stage 1. The
        // runner's own catch is what makes that guarantee hold for the whole chain.
        $outermost = new class implements Middleware {
            public function process(Request $request, callable $next): Response
            {
                throw new RuntimeException('timing failed first');
            }
        };

        $runner = new MiddlewareRunner(
            ['web' => [['stage' => 'request-id-timing', 'middleware' => $outermost]]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500, $e->getMessage())
        );

        $response = $runner->run($this->request(), 'web', static fn (Request $r): Response => new Response(200));

        self::assertSame(500, $response->status);
        self::assertSame('timing failed first', $response->body);
    }

    public function testAnExceptionFromTheTerminalHandlerReachesTheErrorHandler(): void
    {
        $runner = new MiddlewareRunner(
            [],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500, $e->getMessage())
        );

        $response = $runner->run($this->request(), 'web', static function (Request $r): Response {
            throw new RuntimeException('terminal failed');
        });

        self::assertSame(500, $response->status);
        self::assertSame('terminal failed', $response->body);
    }

    public function testAnErrorHandlerThatThrowsIsNotSwallowed(): void
    {
        $runner = new MiddlewareRunner(
            [],
            static function (\Throwable $e, Request $r, string $g): Response {
                throw new RuntimeException('the handler is broken too', 0, $e);
            }
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the handler is broken too');

        $runner->run($this->request(), 'web', static function (Request $r): Response {
            throw new RuntimeException('original');
        });
    }

    public function testAnUnconfiguredGroupStillRunsTheTerminalHandler(): void
    {
        $recorder = new Recorder();
        $runner = new MiddlewareRunner(
            ['web' => [['stage' => 'routing', 'middleware' => $this->recorderMiddleware($recorder, 'routing')]]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );

        $response = $runner->run($this->request(), 'installer', static fn (Request $r): Response => new Response(204));

        self::assertSame(204, $response->status, 'a group with no compiled stack still reaches the controller');
        self::assertSame([], $recorder->log);
    }

    public function testStagesForReportsTheDeclaredStages(): void
    {
        $recorder = new Recorder();

        self::assertSame(MiddlewareRunner::STAGES, $this->runner($recorder)->stagesFor('web'));

        $partial = new MiddlewareRunner(
            ['api' => [['stage' => 'routing', 'middleware' => $this->recorderMiddleware($recorder, 'routing')]]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );

        self::assertSame(['routing'], $partial->stagesFor('api'));
        self::assertSame([], $partial->stagesFor('web'));
    }

    public function testAnOutOfOrderStageIsRejectedAtBuildTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('out of order');

        new MiddlewareRunner(
            ['web' => [
                ['stage' => 'csrf', 'middleware' => $this->recorderMiddleware(new Recorder(), 'csrf')],
                ['stage' => 'authentication', 'middleware' => $this->recorderMiddleware(new Recorder(), 'authentication')],
            ]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );
    }

    public function testAnUnknownStageIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MiddlewareRunner(
            ['web' => [['stage' => 'made-up', 'middleware' => $this->recorderMiddleware(new Recorder(), 'x')]]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );
    }

    public function testADuplicatedStageIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('twice');

        new MiddlewareRunner(
            ['web' => [
                ['stage' => 'csrf', 'middleware' => $this->recorderMiddleware(new Recorder(), 'a')],
                ['stage' => 'csrf', 'middleware' => $this->recorderMiddleware(new Recorder(), 'b')],
            ]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );
    }

    public function testAnUnknownGroupIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown route group');

        new MiddlewareRunner(
            ['frontend' => []],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500)
        );
    }
}
