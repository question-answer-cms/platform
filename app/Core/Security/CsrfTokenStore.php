<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * Storage for synchronizer CSRF tokens, keyed by session and purpose.
 *
 * A synchronizer token has to be *server-side* state: the whole point is that the value the browser
 * submits is compared with a value the server kept, so a cross-site page cannot read or guess it.
 * Keeping the seam narrow means the token manager can be tested without a database and a deployment
 * can put the rows wherever it likes.
 */
interface CsrfTokenStore
{
    public function find(string $sessionId, string $purpose): ?string;

    public function save(string $sessionId, string $purpose, string $token): void;

    /**
     * Remove every purpose's token for a session — used when the session is rotated or destroyed.
     */
    public function forget(string $sessionId): void;
}
