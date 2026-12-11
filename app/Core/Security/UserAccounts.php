<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The account operations authentication needs, isolated from storage.
 *
 * Keeping this an interface lets the login path be tested for its *behaviour* — uniform failures,
 * rehash-on-login, no enumeration — without a database, and lets the database implementation stay a
 * thin adapter whose SQL is tested separately.
 */
interface UserAccounts
{
    /**
     * @return array{id: string, email: string, display_name: string, password_hash: string|null, status: string}|null
     */
    public function findByEmail(string $email): ?array;

    /**
     * @param array{id: string, email: string, display_name: string, password_hash: string, status: string, locale: string} $user
     */
    public function create(array $user): void;

    public function updatePasswordHash(string $userId, string $passwordHash): void;
}
