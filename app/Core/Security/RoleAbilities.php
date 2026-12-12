<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The role-to-ability lookup.
 *
 * Separated from the authorizer so the decision logic can be tested without a database, and so a
 * deployment that keeps roles in configuration rather than in tables can substitute its own
 * implementation without touching the authorization rules.
 */
interface RoleAbilities
{
    /**
     * @param list<string> $roles
     *
     * @return list<string> Permission names granted to any of the roles.
     */
    public function abilitiesFor(array $roles): array;
}
