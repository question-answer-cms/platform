<?php

declare(strict_types=1);

namespace QuestionAnswer\Extensions\SampleBadges;

/**
 * Resolves translated badge strings from the extension's locale catalogs (with "en" fallback).
 */
final class BadgeCatalog
{
    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/';

    private readonly string $langDir;

    /** @var array<string, array<string, string>> */
    private array $loaded = [];

    public function __construct(?string $langDir = null)
    {
        $this->langDir = $langDir ?? dirname(__DIR__) . '/lang';
    }

    public function translate(string $key, string $locale = 'en'): string
    {
        $normalized = preg_match(self::LOCALE_PATTERN, $locale) === 1 ? $locale : 'en';
        $messages = $this->loadLocale($normalized);

        if (isset($messages[$key])) {
            return $messages[$key];
        }

        $fallback = $this->loadLocale('en');

        return $fallback[$key] ?? $key;
    }

    /**
     * @return list<array{slug: string, title: string, description: string}>
     */
    public function all(string $locale = 'en'): array
    {
        return [
            [
                'slug' => 'helpful-answer',
                'title' => $this->translate('badges.helpful.title', $locale),
                'description' => $this->translate('badges.helpful.description', $locale),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function loadLocale(string $locale): array
    {
        if (isset($this->loaded[$locale])) {
            return $this->loaded[$locale];
        }

        $path = $this->langDir . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . 'badges.php';
        if (!is_file($path)) {
            $this->loaded[$locale] = [];

            return [];
        }

        /** @var mixed $raw */
        $raw = require $path;
        if (!is_array($raw)) {
            $this->loaded[$locale] = [];

            return [];
        }

        $clean = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $clean[$k] = $v;
            }
        }

        $this->loaded[$locale] = $clean;

        return $clean;
    }
}
