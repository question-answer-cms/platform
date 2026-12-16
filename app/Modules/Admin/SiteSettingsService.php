<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Security\SecretBox;
use RuntimeException;

/**
 * Manages validated site settings, write-only SecretBox secrets, audit logging,
 * and targeted cache invalidation for administrators (ADMIN-004, SEC-D-05).
 */
final class SiteSettingsService
{
    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,3}$/i';

    /**
     * @var list<string>
     */
    private const REGISTRATION_MODES = ['open', 'moderated', 'invite_only', 'closed'];

    /**
     * @var list<string>
     */
    private const MAIL_TRANSPORTS = ['smtp', 'sendmail', 'log'];

    /**
     * @var list<string>
     */
    private const APPEARANCE_THEMES = ['light', 'dark', 'system'];

    /**
     * Write-only secret field => immutable SecretBox AAD context.
     *
     * @var array<string, string>
     */
    private const SECRET_FIELDS = [
        'smtp_password' => 'settings:smtp_password',
        'dkim_private_key' => 'settings:dkim_private_key',
        'ai_provider_key' => 'settings:ai_provider_key',
    ];

    public function __construct(
        private readonly SettingsStore $store,
        private readonly SecretBox $secretBox,
        private readonly TaggedCache $cache,
        private readonly InvalidationBus $invalidationBus,
        private readonly AuditLogger $audit,
    ) {
    }

    public function current(): SiteSettingsView
    {
        return $this->toView($this->withDefaults($this->store->load()));
    }

    /**
     * Validate and persist administrator settings changes, encrypt any write-only
     * secrets through SecretBox, audit the change, and invalidate affected caches.
     *
     * @param array<string, mixed> $input
     *
     * @throws RuntimeException         When the actor is not an authenticated admin session.
     * @throws InvalidArgumentException When any setting fails validation.
     */
    public function update(Actor $actor, array $input): SiteSettingsView
    {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
        ) {
            $this->audit->record(
                action: 'admin.settings.update',
                actorUserId: $actor->userId,
                targetType: 'settings',
                targetId: 'site',
                outcome: 'denied',
            );

            throw new RuntimeException('Administrator session is required to edit site settings.');
        }

        $existing = $this->withDefaults($this->store->load());
        $next = $existing;
        $changedGroups = [];

        if (array_key_exists('site_name', $input)) {
            $siteName = $this->validateSiteName($input['site_name']);

            if ($siteName !== $existing['site_name']) {
                $next['site_name'] = $siteName;
                $changedGroups['site'] = true;
            }
        }

        if (array_key_exists('enabled_locales', $input)) {
            $enabledLocales = $this->validateLocales($input['enabled_locales']);

            if ($enabledLocales !== $existing['enabled_locales']) {
                $next['enabled_locales'] = $enabledLocales;
                $changedGroups['locales'] = true;
            }
        }

        if (array_key_exists('default_locale', $input)) {
            $defaultLocale = $this->validateDefaultLocale($input['default_locale'], $next['enabled_locales']);

            if ($defaultLocale !== $existing['default_locale']) {
                $next['default_locale'] = $defaultLocale;
                $changedGroups['locales'] = true;
            }
        } elseif (!in_array($next['default_locale'], $next['enabled_locales'], true)) {
            throw new InvalidArgumentException('Default locale must remain in enabled_locales.');
        }

        if (array_key_exists('registration_mode', $input)) {
            $mode = $this->validateEnum($input['registration_mode'], self::REGISTRATION_MODES, 'registration_mode');

            if ($mode !== $existing['registration_mode']) {
                $next['registration_mode'] = $mode;
                $changedGroups['registration'] = true;
            }
        }

        if (array_key_exists('mail_transport', $input)) {
            $transport = $this->validateEnum($input['mail_transport'], self::MAIL_TRANSPORTS, 'mail_transport');

            if ($transport !== $existing['mail_transport']) {
                $next['mail_transport'] = $transport;
                $changedGroups['mail'] = true;
            }
        }

        if (array_key_exists('mail_host', $input)) {
            $host = $this->validateHost($input['mail_host'], $next['mail_transport'] === 'smtp');

            if ($host !== $existing['mail_host']) {
                $next['mail_host'] = $host;
                $changedGroups['mail'] = true;
            }
        } elseif ($next['mail_transport'] === 'smtp' && $next['mail_host'] === '') {
            throw new InvalidArgumentException('SMTP mail transport requires a non-empty mail_host.');
        }

        if (array_key_exists('mail_port', $input)) {
            $port = $this->validatePort($input['mail_port']);

            if ($port !== $existing['mail_port']) {
                $next['mail_port'] = $port;
                $changedGroups['mail'] = true;
            }
        }

        if (array_key_exists('mail_from_address', $input)) {
            $from = $this->validateEmail($input['mail_from_address']);

            if ($from !== $existing['mail_from_address']) {
                $next['mail_from_address'] = $from;
                $changedGroups['mail'] = true;
            }
        }

        if (array_key_exists('appearance_theme', $input)) {
            $theme = $this->validateEnum($input['appearance_theme'], self::APPEARANCE_THEMES, 'appearance_theme');

            if ($theme !== $existing['appearance_theme']) {
                $next['appearance_theme'] = $theme;
                $changedGroups['appearance'] = true;
            }
        }

        if (array_key_exists('brand_accent_hex', $input)) {
            $accent = $this->validateHexColor($input['brand_accent_hex']);

            if ($accent !== $existing['brand_accent_hex']) {
                $next['brand_accent_hex'] = $accent;
                $changedGroups['appearance'] = true;
            }
        }

        foreach (self::SECRET_FIELDS as $field => $aad) {
            $clearKey = 'clear_' . $field;

            if (isset($input[$clearKey]) && $input[$clearKey] === true) {
                $next[$field . '_encrypted'] = null;
                $changedGroups['secrets'] = true;
                continue;
            }

            if (!array_key_exists($field, $input) || $input[$field] === null || $input[$field] === '') {
                continue;
            }

            if (!is_string($input[$field])) {
                throw new InvalidArgumentException(sprintf('Secret field "%s" must be a string.', $field));
            }

            // Write-only: encrypt immediately through SecretBox with immutable AAD; never persist plaintext.
            $next[$field . '_encrypted'] = $this->secretBox->encrypt($input[$field], $aad);
            $changedGroups['secrets'] = true;
        }

        $this->store->save($next);

        $groupList = array_keys($changedGroups);

        if ($groupList !== []) {
            $tags = $this->affectedCacheTags($groupList, $next['enabled_locales']);
            $this->cache->invalidateTags($tags);
            $this->invalidationBus->publish(new ResourceChange(
                resourceType: 'settings',
                resourceId: 'site',
                locales: $next['enabled_locales'],
                changedFields: $groupList,
                becameNonPublic: false,
            ));
        }

        $this->audit->record(
            action: 'admin.settings.update',
            actorUserId: $actor->userId,
            targetType: 'settings',
            targetId: 'site',
            outcome: 'success',
            metadata: [
                'changed_groups' => implode(',', $groupList),
            ],
        );

        return $this->toView($next);
    }

    /**
     * @param list<string> $changedGroups
     * @param list<string> $enabledLocales
     *
     * @return list<string>
     */
    private function affectedCacheTags(array $changedGroups, array $enabledLocales): array
    {
        $tags = ['settings:site'];

        foreach ($changedGroups as $group) {
            $tags[] = 'settings:' . $group;

            if ($group === 'appearance') {
                $tags[] = 'theme:light';
                $tags[] = 'theme:dark';
                $tags[] = 'theme:system';
            }

            if ($group === 'locales' || $group === 'site') {
                foreach ($enabledLocales as $locale) {
                    $tags[] = 'locale:' . strtolower($locale);
                }
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{
     *   site_name: string,
     *   default_locale: string,
     *   enabled_locales: list<string>,
     *   registration_mode: string,
     *   mail_transport: string,
     *   mail_host: string,
     *   mail_port: int,
     *   mail_from_address: string,
     *   appearance_theme: string,
     *   brand_accent_hex: string,
     *   smtp_password_encrypted: ?string,
     *   dkim_private_key_encrypted: ?string,
     *   ai_provider_key_encrypted: ?string
     * }
     */
    private function withDefaults(array $raw): array
    {
        $enabled = ['en'];

        if (isset($raw['enabled_locales']) && is_array($raw['enabled_locales'])) {
            $filtered = [];

            foreach ($raw['enabled_locales'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $filtered[] = trim($item);
                }
            }

            if ($filtered !== []) {
                $enabled = $filtered;
            }
        }

        return [
            'site_name' => isset($raw['site_name']) && is_string($raw['site_name']) ? $raw['site_name'] : 'QuestionAnswer CMS',
            'default_locale' => isset($raw['default_locale']) && is_string($raw['default_locale']) ? $raw['default_locale'] : $enabled[0],
            'enabled_locales' => $enabled,
            'registration_mode' => isset($raw['registration_mode']) && is_string($raw['registration_mode']) ? $raw['registration_mode'] : 'open',
            'mail_transport' => isset($raw['mail_transport']) && is_string($raw['mail_transport']) ? $raw['mail_transport'] : 'log',
            'mail_host' => isset($raw['mail_host']) && is_string($raw['mail_host']) ? $raw['mail_host'] : '',
            'mail_port' => isset($raw['mail_port']) && is_int($raw['mail_port']) ? $raw['mail_port'] : 587,
            'mail_from_address' => isset($raw['mail_from_address']) && is_string($raw['mail_from_address']) ? $raw['mail_from_address'] : 'noreply@example.com',
            'appearance_theme' => isset($raw['appearance_theme']) && is_string($raw['appearance_theme']) ? $raw['appearance_theme'] : 'system',
            'brand_accent_hex' => isset($raw['brand_accent_hex']) && is_string($raw['brand_accent_hex']) ? $raw['brand_accent_hex'] : '#2563EB',
            'smtp_password_encrypted' => isset($raw['smtp_password_encrypted']) && is_string($raw['smtp_password_encrypted']) && $raw['smtp_password_encrypted'] !== '' ? $raw['smtp_password_encrypted'] : null,
            'dkim_private_key_encrypted' => isset($raw['dkim_private_key_encrypted']) && is_string($raw['dkim_private_key_encrypted']) && $raw['dkim_private_key_encrypted'] !== '' ? $raw['dkim_private_key_encrypted'] : null,
            'ai_provider_key_encrypted' => isset($raw['ai_provider_key_encrypted']) && is_string($raw['ai_provider_key_encrypted']) && $raw['ai_provider_key_encrypted'] !== '' ? $raw['ai_provider_key_encrypted'] : null,
        ];
    }

    /**
     * @param array{
     *   site_name: string,
     *   default_locale: string,
     *   enabled_locales: list<string>,
     *   registration_mode: string,
     *   mail_transport: string,
     *   mail_host: string,
     *   mail_port: int,
     *   mail_from_address: string,
     *   appearance_theme: string,
     *   brand_accent_hex: string,
     *   smtp_password_encrypted: ?string,
     *   dkim_private_key_encrypted: ?string,
     *   ai_provider_key_encrypted: ?string
     * } $data
     */
    private function toView(array $data): SiteSettingsView
    {
        return new SiteSettingsView(
            siteName: $data['site_name'],
            defaultLocale: $data['default_locale'],
            enabledLocales: $data['enabled_locales'],
            registrationMode: $data['registration_mode'],
            mailTransport: $data['mail_transport'],
            mailHost: $data['mail_host'],
            mailPort: $data['mail_port'],
            mailFromAddress: $data['mail_from_address'],
            appearanceTheme: $data['appearance_theme'],
            brandAccentHex: $data['brand_accent_hex'],
            hasSmtpPassword: $data['smtp_password_encrypted'] !== null,
            hasDkimPrivateKey: $data['dkim_private_key_encrypted'] !== null,
            hasAiProviderKey: $data['ai_provider_key_encrypted'] !== null,
        );
    }

    private function validateSiteName(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('site_name must be a string.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException('site_name must not contain control characters.');
        }

        $clean = trim(strip_tags($value));

        if ($clean === '' || strlen($clean) > 120) {
            throw new InvalidArgumentException('site_name must be between 1 and 120 characters.');
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    private function validateLocales(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            throw new InvalidArgumentException('enabled_locales must be a non-empty list.');
        }

        $result = [];

        foreach ($value as $tag) {
            if (!is_string($tag)) {
                throw new InvalidArgumentException('Each locale tag must be a string.');
            }

            $trimmed = trim($tag);

            if ($trimmed === '' || strlen($trimmed) > 35 || preg_match(self::LOCALE_PATTERN, $trimmed) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid locale tag "%s".', $tag));
            }

            if (!in_array($trimmed, $result, true)) {
                $result[] = $trimmed;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $enabledLocales
     */
    private function validateDefaultLocale(mixed $value, array $enabledLocales): string
    {
        if (!is_string($value) || !in_array(trim($value), $enabledLocales, true)) {
            throw new InvalidArgumentException('default_locale must be one of the enabled locales.');
        }

        return trim($value);
    }

    /**
     * @param list<string> $allowed
     */
    private function validateEnum(mixed $value, array $allowed, string $field): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid value for %s; allowed: %s.',
                $field,
                implode(', ', $allowed)
            ));
        }

        return $value;
    }

    private function validateHost(mixed $value, bool $required): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('mail_host must be a string.');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            if ($required) {
                throw new InvalidArgumentException('mail_host is required when using SMTP.');
            }

            return '';
        }

        if (preg_match('/[\x00-\x1f\x7f\s\/\\\\]/', $trimmed) === 1 || strlen($trimmed) > 253) {
            throw new InvalidArgumentException('mail_host contains invalid characters.');
        }

        return $trimmed;
    }

    private function validatePort(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > 65535) {
            throw new InvalidArgumentException('mail_port must be an integer between 1 and 65535.');
        }

        return $value;
    }

    private function validateEmail(mixed $value): string
    {
        if (!is_string($value) || filter_var(trim($value), FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('mail_from_address must be a valid email address.');
        }

        return trim($value);
    }

    private function validateHexColor(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^#[0-9a-fA-F]{6}$/', trim($value)) !== 1) {
            throw new InvalidArgumentException('brand_accent_hex must be a 6-digit hex color such as #2563EB.');
        }

        return strtoupper(trim($value));
    }
}
