<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * Validated, data-only language pack declaration (I18N-010 / ADR 0001 D8).
 *
 * Language packs ship locale metadata and message catalogues only: no PHP entrypoint,
 * no hooks, and no executable code.
 */
final readonly class LanguagePackDescriptor
{
    /** @var list<string> */
    public const ALLOWED_DOMAINS = [
        'default',
        'admin',
        'validation',
        'mail',
        'installer',
        'mcp',
    ];

    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,3}$/i';
    private const KEY_PATTERN = '/^[a-z0-9]+(?:\.[a-z0-9_-]+)*$/';
    private const BIDI_OR_CONTROL_PATTERN = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
    private const HTML_TAG_PATTERN = '/<\s*\/?\s*[a-zA-Z][^>]*>/';

    /**
     * @param list<string>                        $domains
     * @param array<string, array<string, string>> $catalogues Map of domain => [messageId => icuPattern].
     *
     * @throws ManifestRejected When the pack violates data-only, locale, domain, HTML, or bidi rules.
     */
    public function __construct(
        public ExtensionManifest $manifest,
        public string $locale,
        public array $domains,
        public int $precedence,
        public array $catalogues,
    ) {
        if ($manifest->type !== 'languages' || $manifest->entrypoint !== null) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT,
                sprintf('"%s" must be of type "languages" with null entrypoint', $manifest->id)
            );
        }

        if ($locale === '' || strlen($locale) > 35 || preg_match(self::LOCALE_PATTERN, $locale) !== 1) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid language pack locale "%s"', $locale)
            );
        }

        if ($domains === []) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('language pack "%s" must declare at least one domain', $manifest->id)
            );
        }

        foreach ($domains as $domain) {
            if (!in_array($domain, self::ALLOWED_DOMAINS, true)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('unsupported language pack domain "%s"', $domain)
                );
            }
        }

        foreach ($catalogues as $domain => $messages) {
            if (!in_array($domain, $domains, true)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('catalogue domain "%s" is not declared in pack "%s"', $domain, $manifest->id)
                );
            }

            foreach ($messages as $key => $pattern) {
                if (preg_match(self::KEY_PATTERN, $key) !== 1) {
                    throw ManifestRejected::because(
                        ManifestRejected::REASON_SCHEMA_VIOLATION,
                        sprintf('invalid message key "%s" in pack "%s"', $key, $manifest->id)
                    );
                }

                if (preg_match(self::BIDI_OR_CONTROL_PATTERN, $pattern) === 1) {
                    throw ManifestRejected::because(
                        ManifestRejected::REASON_SCHEMA_VIOLATION,
                        sprintf('message "%s" in pack "%s" contains forbidden control or bidi characters', $key, $manifest->id)
                    );
                }

                if (preg_match(self::HTML_TAG_PATTERN, $pattern) === 1) {
                    throw ManifestRejected::because(
                        ManifestRejected::REASON_SCHEMA_VIOLATION,
                        sprintf('message "%s" in pack "%s" must not contain raw HTML', $key, $manifest->id)
                    );
                }
            }
        }
    }
}
