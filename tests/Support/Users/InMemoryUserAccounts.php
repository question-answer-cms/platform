<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Users;

use QuestionAnswer\Core\Security\UserAccounts;

/**
 * In-memory accounts, so the services are tested for behaviour without a database.
 */
final class InMemoryUserAccounts implements UserAccounts
{
    /**
     * @var array<string, array{id: string, email: string, display_name: string, password_hash: string|null, status: string}>
     */
    private array $users = [];

    /**
     * @var list<array{userId: string, hash: string}>
     */
    public array $hashUpdates = [];

    /**
     * @param array{id: string, email: string, display_name: string, password_hash: string|null, status: string, locale: string} $user
     */
    public function seed(array $user): void
    {
        $this->users[$user['email']] = [
            'id' => $user['id'],
            'email' => $user['email'],
            'display_name' => $user['display_name'],
            'password_hash' => $user['password_hash'],
            'status' => $user['status'],
        ];
    }

    public function findByEmail(string $email): ?array
    {
        return $this->users[$email] ?? null;
    }

    public function create(array $user): void
    {
        $this->seed($user);
    }

    public function updatePasswordHash(string $userId, string $passwordHash): void
    {
        $this->hashUpdates[] = ['userId' => $userId, 'hash' => $passwordHash];

        foreach ($this->users as $email => $user) {
            if ($user['id'] === $userId) {
                $this->users[$email]['password_hash'] = $passwordHash;
            }
        }
    }

    public function count(): int
    {
        return count($this->users);
    }
}
