<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * A password that does not meet the policy.
 *
 * `violations()` returns every reason, so a form can show all of them at once rather than one per
 * round trip; the exception carries them for callers that prefer to throw.
 */
final class WeakPassword extends RuntimeException
{
    /**
     * @param list<string> $violations
     */
    public function __construct(
        private readonly array $violations,
    ) {
        parent::__construct('The password does not meet the policy: ' . implode('; ', $violations));
    }

    /**
     * @return list<string>
     */
    public function violations(): array
    {
        return $this->violations;
    }
}
