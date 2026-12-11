<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Policy;

/**
 * The single authorization boundary for web, REST and MCP.
 *
 * Every check runs the same five gates and **fails closed at each**:
 *
 * 1. **Pending MFA is never authorized.** A half-authenticated actor can reach the MFA and logout
 *    routes through the session machine; it must not reach anything through this door.
 * 2. **The ability must be granted by one of the actor's roles.** An unknown ability is absent from
 *    every role's grant list, so it is denied without needing a separate registry.
 * 3. **A token actor additionally needs the mapped scope.** The map is injected and never passed by
 *    the caller, so a REST or MCP endpoint cannot skip the check by forgetting an argument — and an
 *    ability with no mapped scope is denied to every token actor, because a token should not
 *    silently inherit everything a session could do.
 * 4. **Sudo-gated abilities need a live sudo window.** Destructive operations ask for a fresh proof
 *    of presence, not just a cookie.
 * 5. **An object policy, when one exists for the resource type, decides the object-level question.**
 *    A policy denial is final; a policy's absence is not an allow.
 *
 * The `authorize()` form throws `AuthorizationDenied`, whose message is identical for every reason.
 */
final class RbacAuthorizer implements Authorizer
{
    /**
     * @param array<string, Policy>      $policies      Resource type to its policy.
     * @param array<string, string>      $abilityScopes Ability to the token scope it requires.
     * @param list<string>               $sudoAbilities Abilities that require a live sudo window.
     * @param (callable(): int)|null     $clock
     */
    public function __construct(
        private readonly RoleAbilities $roles,
        private readonly array $policies = [],
        private readonly array $abilityScopes = [],
        private readonly array $sudoAbilities = [],
        private mixed $clock = null,
    ) {
    }

    public function allows(Actor $actor, string $ability, object|string $resource): bool
    {
        if ($actor->isPendingMfa() || !$actor->isAuthenticated()) {
            return false;
        }

        if (!in_array($ability, $this->roles->abilitiesFor($actor->roles), true)) {
            return false;
        }

        if ($actor->tokenScopes !== null) {
            $scope = $this->abilityScopes[$ability] ?? null;

            // No mapped scope means no token may perform this ability.
            if ($scope === null || !in_array($scope, $actor->tokenScopes, true)) {
                return false;
            }
        }

        if (in_array($ability, $this->sudoAbilities, true) && !$actor->hasValidSudo($this->now())) {
            return false;
        }

        $policy = $this->policies[$this->resourceType($resource)] ?? null;

        if ($policy !== null) {
            return $policy->evaluate($actor, $ability, $resource);
        }

        // An object with no policy is an object nobody has said how to guard; refuse it. A *string*
        // resource is a type reference rather than an instance, so the role grant above is the whole
        // decision there.
        return !is_object($resource);
    }

    public function authorize(Actor $actor, string $ability, object|string $resource): void
    {
        if (!$this->allows($actor, $ability, $resource)) {
            throw AuthorizationDenied::forAbility($ability);
        }
    }

    private function resourceType(object|string $resource): string
    {
        if (is_object($resource)) {
            return $resource::class;
        }

        // A string resource is "type" or "type:id"; the policy map is keyed by type.
        $separator = strpos($resource, ':');

        return $separator === false ? $resource : substr($resource, 0, $separator);
    }

    private function now(): int
    {
        return is_callable($this->clock) ? (int) ($this->clock)() : time();
    }
}
