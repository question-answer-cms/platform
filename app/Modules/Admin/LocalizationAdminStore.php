<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Persistence boundary for locale enablement, message overrides, and revision tracking (I18N-007).
 */
interface LocalizationAdminStore
{
    public function findLocale(string $locale): ?LocaleConfigRecord;

    /**
     * @return list<LocaleConfigRecord>
     */
    public function listLocales(): array;

    public function setLocaleEnabled(string $locale, bool $enabled): LocaleConfigRecord;

    public function defaultLocale(): string;

    /**
     * Reference catalogue messages (key => message) for the default locale and domain.
     *
     * @return array<string, string>
     */
    public function sourceMessages(string $domain): array;

    /**
     * Source revision numbers (key => int) for stale-translation detection.
     *
     * @return array<string, int>
     */
    public function sourceRevisions(string $domain): array;

    /**
     * Current translated/overridden messages (key => message) for a locale and domain.
     *
     * @return array<string, string>
     */
    public function targetMessages(string $locale, string $domain): array;

    /**
     * Revision numbers (key => int) against which each target key was last translated.
     *
     * @return array<string, int>
     */
    public function targetRevisions(string $locale, string $domain): array;

    public function saveOverride(
        string $locale,
        string $domain,
        string $key,
        string $message,
        int $sourceRevision,
    ): void;
}
