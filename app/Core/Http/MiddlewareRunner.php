<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use Closure;
use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use Throwable;

/**
 * Runs the compiled middleware stack for a route group in the fixed order of ADR 0004 D4.
 *
 * The order is a property of the build, not of the code that happens to register a
 * middleware: `fromStacks()` rejects a stack whose stages are out of order, unknown or
 * duplicated, so a misordered pipeline is a deploy failure. That matters because the
 * order is the security model — CSRF before authentication, or cache control before
 * authentication, would each be a vulnerability rather than a style issue.
 *
 * ## The error handler sees more than `ErrorHandlerMiddleware` does
 *
 * `ErrorHandlerMiddleware` is stage 2, so it sees failures from stages 3 onwards. The
 * runner also catches around the whole chain, which means a failure in stage 1 —
 * `RequestIdAndTimingMiddleware` — or in the pipeline construction still reaches the error
 * handler instead of escaping as an unhandled exception. That is deliberately one layer
 * wider than the middleware, and it is tested.
 */
final class MiddlewareRunner
{
    /**
     * Route groups, in documentation order. A group not in this list is a build error.
     *
     * @var list<string>
     */
    public const array GROUPS = ['web', 'public-artifact', 'api', 'mcp', 'admin', 'installer'];

    /**
     * The fixed outer-to-inner stage order (ADR 0004 D4).
     *
     * @var list<string>
     */
    public const array STAGES = [
        'request-id-timing',
        'error-handler',
        'security-headers',
        'request-limits',
        'path-normalization',
        'locale',
        'routing',
        'authentication',
        'rate-limit',
        'csrf',
        'cache-control',
        'controller',
    ];

    /**
     * @var array<string, list<array{stage: string, middleware: Middleware}>>
     */
    private array $stacks;

    /**
     * @param array<string, list<array{stage: string, middleware: Middleware}>> $stacks
     * @param Closure(Throwable, Request, string): Response                     $errorHandler
     *
     * @throws InvalidArgumentException When a group is unknown or a stack is out of order.
     */
    public function __construct(array $stacks, private readonly Closure $errorHandler)
    {
        foreach ($stacks as $group => $stack) {
            if (!in_array($group, self::GROUPS, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown route group "%s"; expected one of %s.',
                    $group,
                    implode(', ', self::GROUPS)
                ));
            }

            $stacks[$group] = self::assertOrdered($group, $stack);
        }

        $this->stacks = $stacks;
    }

    /**
     * Run the group's stack around the terminal handler.
     *
     * A middleware that does not call `$next` short-circuits the chain: the remaining
     * stages and the terminal handler are not invoked, and its response is the result.
     *
     * @param callable(Request): Response $terminal
     */
    public function run(Request $request, string $group, callable $terminal): Response
    {
        $stack = $this->stacks[$group] ?? [];

        $pipeline = $terminal;

        foreach (array_reverse($stack) as $entry) {
            $next = $pipeline;
            $pipeline = static fn (Request $request): Response => $entry['middleware']->process($request, $next);
        }

        try {
            return $pipeline($request);
        } catch (Throwable $exception) {
            return ($this->errorHandler)($exception, $request, $group);
        }
    }

    /**
     * @return list<string>
     */
    public function stagesFor(string $group): array
    {
        return array_column($this->stacks[$group] ?? [], 'stage');
    }

    /**
     * @param list<array{stage: string, middleware: Middleware}> $stack
     *
     * @return list<array{stage: string, middleware: Middleware}>
     */
    private static function assertOrdered(string $group, array $stack): array
    {
        $rank = array_flip(self::STAGES);
        $previous = -1;
        $seen = [];

        foreach ($stack as $entry) {
            $stage = $entry['stage'];

            if (!isset($rank[$stage])) {
                throw new InvalidArgumentException(sprintf(
                    'Group "%s" declares the unknown stage "%s".',
                    $group,
                    $stage
                ));
            }

            if (isset($seen[$stage])) {
                throw new InvalidArgumentException(sprintf(
                    'Group "%s" declares the stage "%s" twice.',
                    $group,
                    $stage
                ));
            }

            if ($rank[$stage] <= $previous) {
                throw new InvalidArgumentException(sprintf(
                    'Group "%s" declares "%s" out of order; the order is fixed by ADR 0004 D4.',
                    $group,
                    $stage
                ));
            }

            $seen[$stage] = true;
            $previous = $rank[$stage];
        }

        return $stack;
    }
}
