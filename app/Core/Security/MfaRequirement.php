<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * Which roles may not sign in without a second factor.
 *
 * A role policy rather than a global switch: an ordinary member may choose MFA, while an
 * administrator or a moderator cannot hold the role without it. The user flag (`mfa_required`) is an
 * additional floor, so revoking a role does not silently remove a requirement an operator set on the
 * account.
 */
final class MfaRequirement
{
    /**
     * @param list<string> $requiredRoles Role keys that must have MFA.
     */
    public function __construct(
        private readonly array $requiredRoles = ['admin', 'moderator'],
    ) {
    }

    /**
     * @param list<string> $roles The actor's role keys.
     */
    public function isRequiredFor(array $roles, bool $userRequiresMfa): bool
    {
        if ($userRequiresMfa) {
            return true;
        }

        foreach ($roles as $role) {
            if (in_array($role, $this->requiredRoles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this actor may proceed with a login that has not completed MFA.
     *
     * @param list<string> $roles
     */
    public function mayBypassMfa(array $roles, bool $userRequiresMfa, bool $enrolled): bool
    {
        return !$enrolled && !$this->isRequiredFor($roles, $userRequiresMfa);
    }
}
