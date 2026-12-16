<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;

/**
 * Administrator localization management, completeness/stale reporting, and XLIFF 2.0 exchange (I18N-007).
 *
 * Enforces:
 * 1. Only authenticated, non-token `admin` sessions may manage locales, overrides, or XLIFF exchange.
 * 2. Default locale cannot be disabled.
 * 3. Message overrides and XLIFF imports validate key existence, reject raw HTML and bidi control
 *    characters, verify balanced ICU braces, invalidate `locale:<tag>` caches, and write AuditLogger rows.
 * 4. XLIFF imports support dry-run preview before applying, and exports are deterministic.
 */
final class LocalizationAdminService
{
    private const BIDI_CONTROL_PATTERN = '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
    private const HTML_TAG_PATTERN = '/<[a-zA-Z\/][^>]*>/';

    public function __construct(
        private readonly LocalizationAdminStore $store,
        private readonly TaggedCache $cache,
        private readonly AuditLogger $audit,
        private readonly XliffCodec $xliff = new XliffCodec(),
    ) {
    }

    /**
     * Enable or disable an installed locale with cache invalidation and audit logging.
     *
     * @throws RuntimeException         When unauthorized or attempting to disable the default locale.
     * @throws InvalidArgumentException When the locale is not installed.
     */
    public function setLocaleEnabled(Actor $actor, string $locale, bool $enabled): LocaleConfigRecord
    {
        $this->assertAdminSession($actor, 'admin.i18n.locale.toggle', $locale);
        $record = $this->store->findLocale($locale);

        if ($record === null) {
            throw new InvalidArgumentException(sprintf('Locale "%s" is not installed.', $locale));
        }

        if ($record->isDefault && !$enabled) {
            $this->audit->record(
                action: 'admin.i18n.locale.toggle',
                actorUserId: $actor->userId,
                targetType: 'locale',
                targetId: $locale,
                outcome: 'denied',
                metadata: ['reason' => 'default_locale_protected'],
            );

            throw new RuntimeException('The default locale cannot be disabled.');
        }

        $updated = $this->store->setLocaleEnabled($locale, $enabled);
        $this->cache->invalidateTags(['locale:' . $locale, 'locales']);

        $this->audit->record(
            action: 'admin.i18n.locale.toggle',
            actorUserId: $actor->userId,
            targetType: 'locale',
            targetId: $locale,
            outcome: 'success',
            metadata: ['enabled' => $enabled],
        );

        return $updated;
    }

    /**
     * Save a single validated message override for an installed locale and domain.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When locale/key is unknown or message fails validation.
     */
    public function setMessageOverride(
        Actor $actor,
        string $locale,
        string $domain,
        string $key,
        string $message,
    ): void {
        $this->assertAdminSession($actor, 'admin.i18n.override.update', $locale . ':' . $domain . ':' . $key);
        $this->requireInstalledLocale($locale);

        $sourceMessages = $this->store->sourceMessages($domain);

        if (!array_key_exists($key, $sourceMessages)) {
            throw new InvalidArgumentException(sprintf('Unknown message key "%s" in domain "%s".', $key, $domain));
        }

        $error = $this->validateMessageText($key, $message);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sourceRevisions = $this->store->sourceRevisions($domain);
        $this->store->saveOverride($locale, $domain, $key, $message, $sourceRevisions[$key] ?? 1);
        $this->cache->invalidateTags(['locale:' . $locale, 'i18n:' . $locale . ':' . $domain]);

        $this->audit->record(
            action: 'admin.i18n.override.update',
            actorUserId: $actor->userId,
            targetType: 'translation_override',
            targetId: $locale . ':' . $domain . ':' . $key,
            outcome: 'success',
            metadata: [
                'locale' => $locale,
                'domain' => $domain,
            ],
        );
    }

    /**
     * Build a completeness and stale-translation report for a locale and domain.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When locale is not installed.
     */
    public function completenessReport(
        Actor $actor,
        string $locale,
        string $domain = 'default',
    ): LocalizationCompletenessReport {
        $this->assertAdminSession($actor, 'admin.i18n.report.view', $locale . ':' . $domain);
        $this->requireInstalledLocale($locale);

        $sourceMessages = $this->store->sourceMessages($domain);
        $sourceRevisions = $this->store->sourceRevisions($domain);
        $targetMessages = $this->store->targetMessages($locale, $domain);
        $targetRevisions = $this->store->targetRevisions($locale, $domain);

        $keys = array_keys($sourceMessages);
        sort($keys, SORT_STRING);

        $missing = [];
        $stale = [];
        $translatedCount = 0;

        foreach ($keys as $key) {
            $value = $targetMessages[$key] ?? null;

            if ($value === null || trim($value) === '') {
                $missing[] = $key;
                continue;
            }

            $translatedCount++;
            $srcRev = $sourceRevisions[$key] ?? 1;
            $trgRev = $targetRevisions[$key] ?? 0;

            if ($trgRev < $srcRev) {
                $stale[] = $key;
            }
        }

        $total = count($keys);
        $percent = $total === 0 ? 100.0 : round(($translatedCount / $total) * 100, 2);

        return new LocalizationCompletenessReport(
            locale: $locale,
            domain: $domain,
            totalKeys: $total,
            translatedKeys: $translatedCount,
            missingKeys: $missing,
            staleKeys: $stale,
            completenessPercent: $percent,
        );
    }

    /**
     * Export a deterministic XLIFF 2.0 catalogue for a target locale and domain.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When locale is not installed.
     */
    public function exportXliff(Actor $actor, string $targetLocale, string $domain = 'default'): string
    {
        $this->assertAdminSession($actor, 'admin.i18n.xliff.export', $targetLocale . ':' . $domain);
        $this->requireInstalledLocale($targetLocale);

        $sourceLocale = $this->store->defaultLocale();
        $sourceMessages = $this->store->sourceMessages($domain);
        $targetMessages = $this->store->targetMessages($targetLocale, $domain);

        $units = [];

        foreach ($sourceMessages as $key => $sourceText) {
            $units[$key] = [
                'source' => $sourceText,
                'target' => $targetMessages[$key] ?? null,
            ];
        }

        return $this->xliff->export($sourceLocale, $targetLocale, $domain, $units);
    }

    /**
     * Validate and preview an XLIFF 2.0 import without mutating stored translations.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When XML is malformed or not XLIFF 2.0.
     */
    public function previewXliffImport(Actor $actor, string $xml): XliffImportPreview
    {
        $this->assertAdminSession($actor, 'admin.i18n.xliff.preview', 'xliff');
        $parsed = $this->xliff->parse($xml);

        return $this->buildPreview($parsed);
    }

    /**
     * Validate and apply an XLIFF 2.0 import atomically with cache invalidation and audit logging.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When validation produces any error.
     */
    public function applyXliffImport(Actor $actor, string $xml): XliffImportPreview
    {
        $this->assertAdminSession($actor, 'admin.i18n.xliff.import', 'xliff');
        $parsed = $this->xliff->parse($xml);
        $preview = $this->buildPreview($parsed);

        if (!$preview->isValid()) {
            $this->audit->record(
                action: 'admin.i18n.xliff.import',
                actorUserId: $actor->userId,
                targetType: 'locale',
                targetId: $preview->targetLocale,
                outcome: 'denied',
                metadata: [
                    'reason' => 'validation_failed',
                    'error_count' => count($preview->errors),
                ],
            );

            throw new InvalidArgumentException('XLIFF import validation failed: ' . implode('; ', $preview->errors));
        }

        $domain = $parsed['domain'];
        $sourceRevisions = $this->store->sourceRevisions($domain);

        foreach ($preview->additions as $key => $message) {
            $this->store->saveOverride($preview->targetLocale, $domain, $key, $message, $sourceRevisions[$key] ?? 1);
        }

        foreach ($preview->updates as $key => $diff) {
            $this->store->saveOverride(
                $preview->targetLocale,
                $domain,
                $key,
                $diff['next'],
                $sourceRevisions[$key] ?? 1,
            );
        }

        $this->cache->invalidateTags([
            'locale:' . $preview->targetLocale,
            'i18n:' . $preview->targetLocale . ':' . $domain,
        ]);

        $this->audit->record(
            action: 'admin.i18n.xliff.import',
            actorUserId: $actor->userId,
            targetType: 'locale',
            targetId: $preview->targetLocale . ':' . $domain,
            outcome: 'success',
            metadata: [
                'added' => count($preview->additions),
                'updated' => count($preview->updates),
                'unchanged' => count($preview->unchanged),
            ],
        );

        return $preview;
    }

    /**
     * @param array{sourceLocale: string, targetLocale: string, domain: string, units: array<string, array{source: string, target: string}>} $parsed
     */
    private function buildPreview(array $parsed): XliffImportPreview
    {
        $targetLocale = $parsed['targetLocale'];
        $domain = $parsed['domain'];
        $errors = [];

        if ($this->store->findLocale($targetLocale) === null) {
            $errors[] = sprintf('Target locale "%s" is not installed.', $targetLocale);

            return new XliffImportPreview($parsed['sourceLocale'], $targetLocale, [], [], [], $errors);
        }

        $sourceMessages = $this->store->sourceMessages($domain);
        $existingTargets = $this->store->targetMessages($targetLocale, $domain);
        $additions = [];
        $updates = [];
        $unchanged = [];

        foreach ($parsed['units'] as $key => $pair) {
            if (!array_key_exists($key, $sourceMessages)) {
                $errors[] = sprintf('Unknown key "%s" not present in default catalogue.', $key);
                continue;
            }

            $validationError = $this->validateMessageText($key, $pair['target']);

            if ($validationError !== null) {
                $errors[] = $validationError;
                continue;
            }

            if (!array_key_exists($key, $existingTargets)) {
                $additions[$key] = $pair['target'];
            } elseif ($existingTargets[$key] === $pair['target']) {
                $unchanged[] = $key;
            } else {
                $updates[$key] = [
                    'previous' => $existingTargets[$key],
                    'next' => $pair['target'],
                ];
            }
        }

        return new XliffImportPreview(
            sourceLocale: $parsed['sourceLocale'],
            targetLocale: $targetLocale,
            additions: $additions,
            updates: $updates,
            unchanged: $unchanged,
            errors: $errors,
        );
    }

    private function validateMessageText(string $key, string $message): ?string
    {
        if (trim($message) === '') {
            return sprintf('Message for "%s" must not be empty.', $key);
        }

        if (preg_match(self::BIDI_CONTROL_PATTERN, $message) === 1) {
            return sprintf('Message for "%s" contains disallowed bidi control characters.', $key);
        }

        if (preg_match(self::HTML_TAG_PATTERN, $message) === 1) {
            return sprintf('Message for "%s" must not contain raw HTML tags.', $key);
        }

        if (!$this->hasBalancedIcuBraces($message)) {
            return sprintf('Message for "%s" has unbalanced ICU braces.', $key);
        }

        return null;
    }

    private function hasBalancedIcuBraces(string $message): bool
    {
        $depth = 0;
        $length = strlen($message);

        for ($i = 0; $i < $length; $i++) {
            $ch = $message[$i];

            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;

                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    private function requireInstalledLocale(string $locale): void
    {
        if ($this->store->findLocale($locale) === null) {
            throw new InvalidArgumentException(sprintf('Locale "%s" is not installed.', $locale));
        }
    }

    private function assertAdminSession(Actor $actor, string $action, string $targetId): void
    {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
        ) {
            $this->audit->record(
                action: $action,
                actorUserId: $actor->userId,
                targetType: 'locale',
                targetId: $targetId,
                outcome: 'denied',
                metadata: ['reason' => 'forbidden'],
            );

            throw new RuntimeException('Administrator session is required.');
        }
    }
}
