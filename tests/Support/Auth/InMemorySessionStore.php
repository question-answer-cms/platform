<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Auth;

use QuestionAnswer\Contracts\Auth\SessionStore;

/**
 * A session store double with the same expiry semantics as the database one.
 *
 * It checks idle and absolute deadlines on read and deletes expired rows, so the manager's tests
 * exercise the behaviour a real deployment gets rather than a store that never expires anything.
 */
final class InMemorySessionStore implements SessionStore
{
    /**
     * @var array<string, array{payload: array<string, mixed>, idle: int, absolute: int}>
     */
    private array $sessions = [];

    /**
     * @param callable(): int|null $clock
     */
    public function __construct(
        private mixed $clock = null,
    ) {
    }

    public function read(string $sessionId): ?array
    {
        $stored = $this->sessions[$sessionId] ?? null;

        if ($stored === null) {
            return null;
        }

        $now = $this->now();

        if ($stored['idle'] <= $now || $stored['absolute'] <= $now) {
            unset($this->sessions[$sessionId]);

            return null;
        }

        // The doubles expose the deadlines the database store derives from its columns.
        return $stored['payload'] + [
            'idle_expires_at' => $stored['idle'],
            'absolute_expires_at' => $stored['absolute'],
        ];
    }

    public function write(string $sessionId, array $payload, int $idleExpiresAt, int $absoluteExpiresAt): void
    {
        $this->sessions[$sessionId] = [
            'payload' => $payload,
            'idle' => $idleExpiresAt,
            'absolute' => $absoluteExpiresAt,
        ];
    }

    public function regenerate(string $oldSessionId): string
    {
        $newSessionId = bin2hex(random_bytes(16));
        $stored = $this->sessions[$oldSessionId] ?? null;

        if ($stored !== null) {
            unset($this->sessions[$oldSessionId]);
            $this->sessions[$newSessionId] = $stored;
        }

        return $newSessionId;
    }

    public function destroy(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }

    public function revokeForUser(string $userId, ?string $exceptSessionId = null): int
    {
        $removed = 0;

        foreach ($this->sessions as $sessionId => $stored) {
            if (($stored['payload']['user_id'] ?? null) !== $userId) {
                continue;
            }

            if ($exceptSessionId !== null && $sessionId === $exceptSessionId) {
                continue;
            }

            unset($this->sessions[$sessionId]);
            $removed++;
        }

        return $removed;
    }

    public function count(): int
    {
        return count($this->sessions);
    }

    public function has(string $sessionId): bool
    {
        return isset($this->sessions[$sessionId]);
    }

    private function now(): int
    {
        return is_callable($this->clock) ? (int) ($this->clock)() : time();
    }
}
