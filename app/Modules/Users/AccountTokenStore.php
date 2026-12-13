<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * Single-use account tokens: email verification, password reset and email change.
 *
 * Only the **hash** of a token is stored. A database dump therefore cannot be used to reset anyone's
 * password, which is the whole reason the raw value is returned to the caller once and never again.
 */
interface AccountTokenStore
{
    public function issue(string $purpose, string $userId, string $tokenHash, int $expiresAt): void;

    /**
     * Atomically spend a token. Returns the user id, or null when the token is unknown, expired or
     * already used — the three cases are deliberately one answer.
     */
    public function consume(string $purpose, string $tokenHash): ?string;

    /**
     * Invalidate every outstanding token of a purpose for a user, e.g. after a successful reset.
     */
    public function invalidateFor(string $userId, string $purpose): void;
}
