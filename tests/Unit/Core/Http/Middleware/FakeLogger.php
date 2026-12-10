<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http\Middleware;

use QuestionAnswer\Contracts\Logging\Logger;

/**
 * A Logger double that records every call.
 */
final class FakeLogger implements Logger
{
    /**
     * @var list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public array $entries = [];

    public function __construct(private readonly bool $throwOnLog = false)
    {
    }

    public function log(string $level, string $message, array $context = []): void
    {
        if ($this->throwOnLog) {
            throw new \RuntimeException('the logger is broken');
        }

        $this->entries[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }
}
