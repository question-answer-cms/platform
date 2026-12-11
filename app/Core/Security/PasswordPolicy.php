<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The ASVS password policy: length, similarity to the identifier, and a common-password check.
 *
 * The rules are deliberately about the **password**, not about composition. Requiring a digit, a
 * symbol and a capital produces `Password1!` and nothing else — it narrows the search space an
 * attacker has to try while making the password harder for a person to remember. Length plus a
 * breach check is the advice NIST has given since 2017 and ASVS follows.
 *
 * The email local part and the handle are checked because they are the two values an attacker tries
 * first, and they are what a person reaches for when asked for "something memorable".
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    public const MAX_LENGTH = 128;

    /**
     * Below this length a match against the identifier is more likely coincidence than reuse.
     */
    public const MIN_IDENTIFIER_FRAGMENT = 3;

    public function __construct(
        private readonly CommonPasswordChecker $common = new CommonPasswordChecker(),
    ) {
    }

    /**
     * Every reason the password is unacceptable, or an empty list.
     *
     * Returning all violations at once lets a form show them together; the alternative is one
     * rejection per round trip, which teaches the user to pick the shortest allowed password.
     *
     * @return list<string>
     */
    public function violations(string $password, ?string $email = null, ?string $handle = null): array
    {
        $violations = [];
        $length = mb_strlen($password);

        if ($length < self::MIN_LENGTH) {
            $violations[] = sprintf('Use at least %d characters.', self::MIN_LENGTH);
        }

        if ($length > self::MAX_LENGTH) {
            $violations[] = sprintf('Use at most %d characters.', self::MAX_LENGTH);
        }

        if (trim($password) === '') {
            $violations[] = 'The password must not be blank.';
        }

        if ($this->common->isCommon($password)) {
            $violations[] = 'This password appears in a list of commonly used passwords.';
        }

        foreach (['email' => $email, 'handle' => $handle] as $label => $identifier) {
            if ($this->containsIdentifier($password, $identifier)) {
                $violations[] = sprintf('The password must not contain your %s.', $label);
            }
        }

        return $violations;
    }

    /**
     * @throws WeakPassword When the password violates the policy.
     */
    public function assertStrong(string $password, ?string $email = null, ?string $handle = null): void
    {
        $violations = $this->violations($password, $email, $handle);

        if ($violations !== []) {
            throw new WeakPassword($violations);
        }
    }

    public function isAcceptable(string $password, ?string $email = null, ?string $handle = null): bool
    {
        return $this->violations($password, $email, $handle) === [];
    }

    private function containsIdentifier(string $password, ?string $identifier): bool
    {
        if ($identifier === null) {
            return false;
        }

        // Compare against the local part of an email, not the domain: everybody's address shares a
        // domain, and rejecting "gmail" would be a rule nobody could follow.
        $candidate = str_contains($identifier, '@')
            ? (string) strstr($identifier, '@', true)
            : $identifier;

        $candidate = trim($candidate);

        if (mb_strlen($candidate) < self::MIN_IDENTIFIER_FRAGMENT) {
            return false;
        }

        return str_contains(mb_strtolower($password), mb_strtolower($candidate));
    }
}
