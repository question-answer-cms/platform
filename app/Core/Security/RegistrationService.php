<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\PasswordHasher;

/**
 * Registration: validate the identifier, enforce the policy, hash, store.
 *
 * A duplicate address and malformed input produce the **same** refusal, so registration cannot be
 * used to discover which addresses exist. The specific reason is available to the caller for
 * logging, but the message a visitor sees is one sentence either way.
 */
final class RegistrationService
{
    /**
     * @param callable(): string|null $idGenerator
     */
    public function __construct(
        private readonly UserAccounts $accounts,
        private readonly PasswordHasher $hasher,
        private readonly PasswordPolicy $policy,
        private mixed $idGenerator = null,
    ) {
    }

    /**
     * @return array{id: string, email: string, display_name: string, status: string, locale: string}
     *
     * @throws RegistrationRefused
     */
    public function register(
        string $email,
        string $displayName,
        string $password,
        string $locale = 'en',
    ): array {
        $email = trim($email);
        $displayName = trim($displayName);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $displayName === '') {
            throw RegistrationRefused::becauseAccountMayExist();
        }

        try {
            $this->policy->assertStrong($password, $email, $displayName);
        } catch (WeakPassword $weak) {
            throw RegistrationRefused::becauseWeakPassword($weak->violations());
        }

        if ($this->accounts->findByEmail($email) !== null) {
            throw RegistrationRefused::becauseAccountMayExist();
        }

        $id = $this->nextId();

        $this->accounts->create([
            'id' => $id,
            'email' => $email,
            'display_name' => $displayName,
            'password_hash' => $this->hasher->hash($password),
            'status' => 'active',
            'locale' => $locale,
        ]);

        return [
            'id' => $id,
            'email' => $email,
            'display_name' => $displayName,
            'status' => 'active',
            'locale' => $locale,
        ];
    }

    private function nextId(): string
    {
        if (is_callable($this->idGenerator)) {
            return (string) ($this->idGenerator)();
        }

        // The users table allocates identifiers in the application (BIGINT UNSIGNED), so the
        // default is a random 62-bit value. A collision is a unique-key violation the caller
        // surfaces as a generic refusal, and it is vanishingly unlikely at this width.
        return (string) random_int(1, 2 ** 62);
    }
}
