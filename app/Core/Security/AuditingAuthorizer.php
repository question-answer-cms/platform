<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Records a denial without changing the decision.
 *
 * A denied request is the most interesting event an authorisation layer produces — someone tried
 * something they could not do — and the usual failure is that the check returns false and nothing
 * remembers it. This decorator writes the row and re-throws the same exception, so callers cannot
 * tell the difference and the decision cannot be influenced by whether the audit write succeeded.
 */
final class AuditingAuthorizer implements Authorizer
{
    public function __construct(
        private readonly Authorizer $inner,
        private readonly AuditLogger $audit,
    ) {
    }

    public function allows(Actor $actor, string $ability, object|string $resource): bool
    {
        $allowed = $this->inner->allows($actor, $ability, $resource);

        if (!$allowed) {
            $this->recordDenial($actor, $ability, $resource);
        }

        return $allowed;
    }

    public function authorize(Actor $actor, string $ability, object|string $resource): void
    {
        try {
            $this->inner->authorize($actor, $ability, $resource);
        } catch (AuthorizationDenied $denied) {
            $this->recordDenial($actor, $ability, $resource);

            throw $denied;
        }
    }

    private function recordDenial(Actor $actor, string $ability, object|string $resource): void
    {
        $this->audit->record(
            action: AuditActions::AUTHORIZATION_DENIED,
            actorUserId: $actor->userId,
            // target_id is a BIGINT, so an ability name cannot live there; the ability goes in the
            // metadata, where it is queryable and cannot corrupt the key.
            targetType: is_string($resource) ? 'ability' : $resource::class,
            targetId: '',
            outcome: 'denied',
            metadata: [
                'ability' => $ability,
                'resource' => is_string($resource) ? $resource : '',
                // The actor's state is safe to record: "pending_mfa" or "anonymous" is not a secret and
                // is the first thing a reviewer asks about a denial.
                'actor_state' => $actor->state,
            ],
        );
    }
}
