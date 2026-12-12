<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Core\Security\AuthorizationDenied;

/**
 * An authorizer for service tests: allows the listed abilities, denies everything else.
 */
final class RecordingAuthorizer implements Authorizer
{
    /**
     * @var list<array{string, string}>
     */
    public array $checks = [];

    /**
     * @param list<string> $allowed
     */
    public function __construct(
        private readonly array $allowed = ['question.create', 'question.edit', 'question.publish', 'question.close', 'question.delete'],
    ) {
    }

    public function allows(Actor $actor, string $ability, object|string $resource): bool
    {
        return in_array($ability, $this->allowed, true);
    }

    public function authorize(Actor $actor, string $ability, object|string $resource): void
    {
        $this->checks[] = [$ability, is_string($resource) ? $resource : $resource::class];

        if (!$this->allows($actor, $ability, $resource)) {
            throw AuthorizationDenied::forAbility($ability);
        }
    }
}
