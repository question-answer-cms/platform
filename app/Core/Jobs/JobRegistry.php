<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Jobs;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;

/**
 * The compiled map of job type to handler.
 *
 * Handlers are registered explicitly at build time — there is no discovery, because a job
 * type that only exists as a class name found by scanning is a job the scheduler cannot
 * guarantee it can run after a deploy.
 */
final class JobRegistry
{
    /**
     * @var array<string, JobHandler>
     */
    private array $handlers = [];

    public function register(JobHandler $handler): void
    {
        $type = $handler->supports();

        if ($type === '') {
            throw new InvalidArgumentException('A job handler must declare a non-empty type.');
        }

        if (isset($this->handlers[$type])) {
            throw new InvalidArgumentException(sprintf('A handler is already registered for job type "%s".', $type));
        }

        $this->handlers[$type] = $handler;
    }

    public function has(string $type): bool
    {
        return isset($this->handlers[$type]);
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->handlers);
    }

    public function run(Job $job): void
    {
        $handler = $this->handlers[$job->type] ?? null;

        if ($handler === null) {
            // Unknown types are a fatal condition, not a retryable one: no amount of
            // retrying will register a handler that does not exist.
            throw new UnknownJobType(sprintf('No handler is registered for job type "%s".', $job->type));
        }

        $handler->handle($job);
    }
}
