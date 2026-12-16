<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Sanitized read view of site settings for the admin UI (ADMIN-004).
 *
 * Secret fields are represented strictly as boolean presence flags (`has*`):
 * neither plaintext secrets nor ciphertext envelopes are ever exposed on this view.
 */
final readonly class SiteSettingsView
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        public string $siteName,
        public string $defaultLocale,
        public array $enabledLocales,
        public string $registrationMode,
        public string $mailTransport,
        public string $mailHost,
        public int $mailPort,
        public string $mailFromAddress,
        public string $appearanceTheme,
        public string $brandAccentHex,
        public bool $hasSmtpPassword,
        public bool $hasDkimPrivateKey,
        public bool $hasAiProviderKey,
    ) {
    }
}
