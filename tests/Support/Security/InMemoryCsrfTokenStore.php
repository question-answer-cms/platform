<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Security;

use QuestionAnswer\Core\Security\CsrfTokenStore;

/**
 * A CSRF token store that lives in a PHP array, for middleware and manager tests.
 */
final class InMemoryCsrfTokenStore implements CsrfTokenStore
{
    /**
     * @var array<string, string>
     */
    private array $tokens = [];

    public function find(string $sessionId, string $purpose): ?string
    {
        return $this->tokens[$sessionId . '|' . $purpose] ?? null;
    }

    public function save(string $sessionId, string $purpose, string $token): void
    {
        $this->tokens[$sessionId . '|' . $purpose] = $token;
    }

    public function forget(string $sessionId): void
    {
        foreach (array_keys($this->tokens) as $key) {
            if (str_starts_with($key, $sessionId . '|')) {
                unset($this->tokens[$key]);
            }
        }
    }

    public function count(): int
    {
        return count($this->tokens);
    }
}
