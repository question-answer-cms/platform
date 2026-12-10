<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

/**
 * Shared call log for the middleware doubles in MiddlewareRunnerTest.
 */
final class Recorder
{
    /**
     * @var list<string>
     */
    public array $log = [];
}
