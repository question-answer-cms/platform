<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Localization\CatalogueLoader;

/**
 * A loader over an already-compiled catalogue map.
 *
 * This is the request-path loader: the artifact compiler has resolved precedence and merged
 * every layer, so `load()` is an array lookup. Nothing here touches the filesystem, which is what
 * "the request path performs no directory scanning" means in practice.
 */
final class CompiledCatalogueLoader implements CatalogueLoader
{
    /**
     * @param array<string, array<string, array<string, string>>> $catalogues Locale, then domain, then message ID.
     */
    public function __construct(
        private readonly array $catalogues,
    ) {
    }

    public function load(string $locale, string $domain = 'default'): array
    {
        if (!isset($this->catalogues[$locale])) {
            throw new InvalidArgumentException(sprintf('The locale "%s" is not installed.', $locale));
        }

        if (!isset($this->catalogues[$locale][$domain])) {
            throw new InvalidArgumentException(sprintf(
                'The domain "%s" is not available for locale "%s".',
                $domain,
                $locale
            ));
        }

        return $this->catalogues[$locale][$domain];
    }

    public function domains(string $locale): array
    {
        if (!isset($this->catalogues[$locale])) {
            throw new InvalidArgumentException(sprintf('The locale "%s" is not installed.', $locale));
        }

        return array_keys($this->catalogues[$locale]);
    }

    public function version(string $locale, string $domain = 'default'): string
    {
        return hash('sha256', json_encode($this->load($locale, $domain), JSON_THROW_ON_ERROR));
    }
}
