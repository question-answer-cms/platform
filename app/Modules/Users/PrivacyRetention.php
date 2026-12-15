<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * What happens to each category of personal data on account deletion (SEC-008).
 *
 * This is the retention table: a category is either **purged** (rows deleted), **anonymised** (rows
 * kept but no longer attributable to the person) or **deleted**. Authored content is anonymised so a
 * thread stays intact; everything that exists only to serve the person is purged.
 *
 * A retention period is recorded per category as a number of days; zero means "on the request". The
 * service applies the treatment immediately, so the table is the documented policy the deletion
 * honours rather than a scheduler.
 */
final class PrivacyRetention
{
    /**
     * @var array<string, array{treatment: string, days: int}>
     */
    public const TABLE = [
        'sessions' => ['treatment' => 'purge', 'days' => 0],
        'tokens' => ['treatment' => 'purge', 'days' => 0],
        'mfa_credentials' => ['treatment' => 'purge', 'days' => 0],
        'mfa_recovery_codes' => ['treatment' => 'purge', 'days' => 0],
        'bookmarks' => ['treatment' => 'purge', 'days' => 0],
        'notifications' => ['treatment' => 'purge', 'days' => 0],
        'notification_preferences' => ['treatment' => 'purge', 'days' => 0],
        'votes' => ['treatment' => 'purge', 'days' => 0],
        'role_assignments' => ['treatment' => 'purge', 'days' => 0],
        'authored_content' => ['treatment' => 'anonymise', 'days' => 0],
        'account' => ['treatment' => 'delete', 'days' => 0],
    ];

    /**
     * Tables purged by `user_id` before the account row itself is deleted.
     *
     * @var list<string>
     */
    public const PURGE_TABLES = [
        'sessions',
        'tokens',
        'mfa_credentials',
        'mfa_recovery_codes',
        'bookmarks',
        'notifications',
        'notification_preferences',
        'votes',
        'role_user',
    ];

    /**
     * @return array<string, array{treatment: string, days: int}>
     */
    public function table(): array
    {
        return self::TABLE;
    }

    public function treatment(string $category): string
    {
        return self::TABLE[$category]['treatment'] ?? throw PrivacyRejected::because('unknown retention category');
    }
}
