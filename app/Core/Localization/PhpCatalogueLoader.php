<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Localization\CatalogueLoader;

/**
 * A loader that reads `resources/lang/{locale}/{domain}.php` from a declared manifest.
 *
 * The manifest exists so the loader **never scans a directory**: the set of locales and domains
 * is known, and a path is computed rather than discovered. That also makes the locale safe to
 * use in a path — a value that is not in the manifest is rejected before any filesystem call, so
 * a request-derived locale cannot traverse out of the language directory.
 */
final class PhpCatalogueLoader implements CatalogueLoader
{
    /**
     * @param array<string, list<string>> $manifest Locale to its declared domains.
     */
    public function __construct(
        private readonly string $basePath,
        private readonly array $manifest,
    ) {
    }

    public function load(string $locale, string $domain = 'default'): array
    {
        $this->assertDeclared($locale, $domain);

        $path = rtrim($this->basePath, '/\\') . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . $domain . '.php';

        if (!is_file($path)) {
            throw new InvalidArgumentException(sprintf(
                'The catalogue "%s" for locale "%s" is declared but missing at the expected path.',
                $domain,
                $locale
            ));
        }

        /** @var mixed $messages */
        $messages = require $path;

        if (!is_array($messages)) {
            throw new InvalidArgumentException(sprintf('The catalogue file for "%s/%s" must return an array.', $locale, $domain));
        }

        $catalogue = [];

        foreach ($messages as $key => $message) {
            if (!is_string($key) || !is_string($message)) {
                throw new InvalidArgumentException(sprintf(
                    'Every entry in the catalogue "%s/%s" must be a string key and a string message.',
                    $locale,
                    $domain
                ));
            }

            $catalogue[$key] = $message;
        }

        return $catalogue;
    }

    public function domains(string $locale): array
    {
        return $this->manifest[$locale] ?? [];
    }

    public function version(string $locale, string $domain = 'default'): string
    {
        return hash('sha256', json_encode($this->load($locale, $domain), JSON_THROW_ON_ERROR));
    }

    private function assertDeclared(string $locale, string $domain): void
    {
        $domains = $this->manifest[$locale] ?? null;

        if ($domains === null) {
            throw new InvalidArgumentException(sprintf('The locale "%s" is not installed.', $locale));
        }

        if (!in_array($domain, $domains, true)) {
            throw new InvalidArgumentException(sprintf(
                'The domain "%s" is not declared for locale "%s".',
                $domain,
                $locale
            ));
        }
    }
}
