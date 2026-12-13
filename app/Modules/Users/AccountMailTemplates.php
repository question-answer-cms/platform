<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use InvalidArgumentException;

/**
 * Recipient-locale mail templates, read from the language catalogue.
 *
 * Fallback is **per key**, not per file: a translation that has not caught up with a new email still
 * sends the English wording for that key rather than a blank body. The locale is validated against a
 * strict pattern before it reaches the filesystem, so a request-derived value cannot traverse out of
 * the catalogue directory.
 */
final class AccountMailTemplates
{
    /**
     * @var list<string>
     */
    public const KINDS = ['verify_email', 'password_reset', 'email_change', 'security_alert'];

    /**
     * @var array<string, array<string, string>>
     */
    private array $cache = [];

    public function __construct(
        private readonly string $directory,
    ) {
    }

    /**
     * @param array<string, string> $variables
     *
     * @return array{subject: string, text: string, html: string}
     *
     * @throws InvalidArgumentException When the kind is not one of the known emails.
     */
    public function render(string $kind, string $locale, array $variables): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unknown mail template kind: ' . $kind);
        }

        $catalogue = $this->load($locale);

        return [
            'subject' => $this->substitute($this->lookup($catalogue, 'mail.' . $kind . '.subject'), $variables, false),
            'text' => $this->substitute($this->lookup($catalogue, 'mail.' . $kind . '.text'), $variables, false),
            'html' => $this->substitute($this->lookup($catalogue, 'mail.' . $kind . '.html'), $variables, true),
        ];
    }

    /**
     * @param array<string, string> $variables
     */
    private function substitute(string $template, array $variables, bool $escape): string
    {
        $replacements = [];

        foreach ($variables as $name => $value) {
            $replacements['{' . $name . '}'] = $escape
                ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                : $value;
        }

        return strtr($template, $replacements);
    }

    /**
     * @param array<string, string> $catalogue
     */
    private function lookup(array $catalogue, string $key): string
    {
        $value = $catalogue[$key] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        // Per-key fallback: a missing translation must not produce a blank email.
        $fallback = $this->load('en');

        return is_string($fallback[$key] ?? null) ? $fallback[$key] : '';
    }

    /**
     * @return array<string, string>
     */
    private function load(string $locale): array
    {
        if (preg_match('/^[a-z]{2}(?:-[A-Za-z0-9]{2,8})*$/', $locale) !== 1) {
            $locale = 'en';
        }

        if (isset($this->cache[$locale])) {
            return $this->cache[$locale];
        }

        $path = $this->directory . '/' . $locale . '/mail.php';

        if (!is_file($path)) {
            $path = $this->directory . '/en/mail.php';
            $locale = 'en';
        }

        /** @var mixed $catalogue */
        $catalogue = require $path;
        $entries = [];

        if (is_array($catalogue)) {
            foreach ($catalogue as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $entries[$key] = $value;
                }
            }
        }

        $this->cache[$locale] = $entries;

        return $entries;
    }
}
