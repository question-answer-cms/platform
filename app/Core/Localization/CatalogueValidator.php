<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

/**
 * Checks catalogues before they are compiled.
 *
 * The default locale is the fallback for every other locale, so a key that is missing from it
 * is a key that cannot be served at all. That is a build failure, not a gap a request can
 * recover from — which is exactly what "a missing default-locale key fails the build" requires.
 */
final class CatalogueValidator
{
    /**
     * @param array<string, string> $defaultCatalogue The default locale's catalogue for one domain.
     * @param array<string, string> $catalogue        The locale being checked.
     *
     * @throws CatalogueBuildFailed When a key is missing from the default catalogue, or a locale
     *                              omits a key the default provides (which would fall back silently).
     */
    public function assertComplete(string $locale, array $defaultCatalogue, array $catalogue): void
    {
        if ($defaultCatalogue === []) {
            throw new CatalogueBuildFailed('The default locale catalogue must not be empty.');
        }

        foreach (array_keys($catalogue) as $key) {
            if (!array_key_exists($key, $defaultCatalogue)) {
                throw new CatalogueBuildFailed(sprintf(
                    'Locale "%s" defines "%s", which the default locale does not: the fallback would be missing it.',
                    $locale,
                    $key
                ));
            }
        }

        $missing = array_diff(array_keys($defaultCatalogue), array_keys($catalogue));

        if ($missing !== []) {
            throw new CatalogueBuildFailed(sprintf(
                'Locale "%s" is missing %d key(s) the default locale provides: %s.',
                $locale,
                count($missing),
                implode(', ', $missing)
            ));
        }
    }

    /**
     * @param array<string, array<string, string>> $catalogues Locale to catalogue for one domain.
     *
     * @throws CatalogueBuildFailed
     */
    public function assertAll(string $defaultLocale, array $catalogues): void
    {
        $default = $catalogues[$defaultLocale] ?? null;

        if ($default === null) {
            throw new CatalogueBuildFailed(sprintf('The default locale "%s" has no catalogue.', $defaultLocale));
        }

        foreach ($catalogues as $locale => $catalogue) {
            $this->assertComplete($locale, $default, $catalogue);
        }
    }
}
