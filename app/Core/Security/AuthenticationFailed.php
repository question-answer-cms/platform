<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * One failure for every reason a login did not succeed.
 *
 * Unknown address, wrong password, disabled account and pending verification all raise this, with
 * the same message. Distinguishing them is an account-enumeration oracle: an attacker learns which
 * addresses exist from the error text alone, at no cost.
 */
final class AuthenticationFailed extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The email address or password is incorrect.');
    }
}
