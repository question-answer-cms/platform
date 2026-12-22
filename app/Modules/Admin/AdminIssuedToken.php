<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * One-time token issuance view returned strictly once when an admin creates a token (ADMIN-007).
 */
final readonly class AdminIssuedToken
{
    public function __construct(
        public AdminTokenRecord $record,
        public string $plainTextToken,
    ) {
    }
}
