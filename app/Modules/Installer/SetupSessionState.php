<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable active browser installer session state (INS-002).
 */
final readonly class SetupSessionState
{
    public function __construct(
        public string $sessionId,
        public int $startedAt,
        public int $expiresAt,
    ) {
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
