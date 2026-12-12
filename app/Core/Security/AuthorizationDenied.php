<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * Authorization was refused.
 *
 * The message is deliberately the same for every reason: an anonymous visitor, a pending-MFA actor,
 * a missing role, an insufficient token scope and an object-level policy denial all read identically.
 * Telling a caller *which* check failed tells an attacker what to try next, and the response body is
 * the wrong place to explain a permission model.
 */
final class AuthorizationDenied extends RuntimeException
{
    public static function forAbility(string $ability): self
    {
        return new self('You are not permitted to perform this action.');
    }

    public function statusCode(): int
    {
        return 403;
    }
}
