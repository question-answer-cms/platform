<?php

declare(strict_types=1);

namespace QuestionAnswer\Contracts\Auth;

/**
 * Central server-side object authorization boundary shared by web, REST and MCP.
 *
 * Implementations always evaluate object-level policies server-side and fail
 * closed on unknown abilities or pending_mfa actors (SEC-B-01).
 *
 * Token scopes are resolved by the implementation, never passed by the caller:
 * each ability maps to the scope it requires in a map compiled with the
 * policies. When the actor holds API/MCP $tokenScopes, the mapped scope must
 * ALSO be present, and an ability with no mapped scope is denied to every
 * token actor (SEC-B-02). A caller therefore cannot skip the scope check by
 * forgetting an argument.
 *
 * See docs/FRAMEWORK_ARCHITECTURE.md and docs/SECURITY_REQUIREMENTS.md (SEC-B).
 */
interface Authorizer
{
    /**
     * Report whether $actor may perform $ability on $resource.
     */
    public function allows(Actor $actor, string $ability, object|string $resource): bool;

    /**
     * Assert that $actor may perform $ability on $resource, throwing on denial.
     *
     * @throws \RuntimeException When authorization is denied.
     */
    public function authorize(Actor $actor, string $ability, object|string $resource): void;
}
