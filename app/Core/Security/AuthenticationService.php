<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\PasswordHasher;

/**
 * Login: one success path, one indistinguishable failure path.
 *
 * Every rejection — unknown address, wrong password, disabled account, an account with no password
 * — raises the same `AuthenticationFailed`, and the unknown-address path deliberately performs a
 * hash verification against a dummy hash first. Without that, "no such user" returns in
 * microseconds while "wrong password" takes the tens of milliseconds Argon2id needs, and the
 * difference is a remote account-enumeration oracle that needs no special tooling.
 *
 * Rehash-on-login is here because login is the only moment the plaintext password is available; a
 * background job cannot upgrade a hash it cannot compute.
 */
final class AuthenticationService
{
    private string $dummyHash;

    public function __construct(
        private readonly UserAccounts $accounts,
        private readonly PasswordHasher $hasher,
        ?string $dummyHash = null,
    ) {
        // Computed once per instance: a placeholder hash of the same algorithm, used only to spend
        // comparable time when there is no real hash to verify against.
        $this->dummyHash = $dummyHash ?? $hasher->hash(bin2hex(random_bytes(16)));
    }

    /**
     * @return array{id: string, email: string, display_name: string, password_hash: string|null, status: string}
     *
     * @throws AuthenticationFailed
     */
    public function login(string $email, string $password): array
    {
        $user = $this->accounts->findByEmail(trim($email));

        if ($user === null) {
            // Spend the same time as a real verification, then fail identically.
            $this->hasher->verify($password, $this->dummyHash);

            throw new AuthenticationFailed();
        }

        $stored = $user['password_hash'] ?? null;

        if ($stored === null || $stored === '') {
            $this->hasher->verify($password, $this->dummyHash);

            throw new AuthenticationFailed();
        }

        if (!$this->hasher->verify($password, $stored)) {
            throw new AuthenticationFailed();
        }

        if ($user['status'] !== 'active') {
            throw new AuthenticationFailed();
        }

        if ($this->hasher->needsRehash($stored)) {
            $this->accounts->updatePasswordHash($user['id'], $this->hasher->hash($password));
            $user['password_hash'] = $this->hasher->hash($password);
        }

        return $user;
    }
}
