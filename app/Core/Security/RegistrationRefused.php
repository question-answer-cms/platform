<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * Registration was refused.
 *
 * The message is deliberately identical whether the address already exists or the data is invalid,
 * so registration cannot be used to enumerate accounts. The caller shows one generic sentence; the
 * specific reason belongs in the server log, not the response.
 */
final class RegistrationRefused extends RuntimeException
{
    public static function becauseAccountMayExist(): self
    {
        return new self('The account could not be created with those details.');
    }

    /**
     * @param list<string> $violations
     */
    public static function becauseWeakPassword(array $violations): self
    {
        $failure = new self('The account could not be created with those details.');
        $failure->violations = $violations;

        return $failure;
    }

    /**
     * Password-policy violations, for a form to render. Never includes the password itself.
     *
     * @var list<string>
     */
    public array $violations = [];
}
