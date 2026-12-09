<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Localization\CatalogueLoader;
use QuestionAnswer\Contracts\Localization\LocaleResolver;
use QuestionAnswer\Contracts\Localization\Translator;

/**
 * Renders catalogue messages through the bounded fallback chain.
 *
 * Lookup order is the resolver's chain — the locale itself if installed, its language, then the
 * site default — so a partially translated locale renders what it has and falls back for the
 * rest instead of showing message IDs. A message ID that exists nowhere is an error rather than
 * a silent echo of the ID: an untranslated string is a defect to surface, not to render.
 */
final class IcuTranslator implements Translator
{
    /**
     * @param list<string> $available Installed and enabled locales.
     */
    public function __construct(
        private readonly CatalogueLoader $loader,
        private readonly IcuMessageFormatter $formatter,
        private readonly LocaleResolver $resolver,
        private readonly array $available,
        private readonly string $defaultLocale,
        private readonly string $domain = 'default',
        private readonly ?string $locale = null,
    ) {
    }

    public function translate(string $messageId, array $parameters = [], ?string $locale = null): string
    {
        $requested = $locale ?? $this->locale ?? $this->defaultLocale;

        foreach ($this->chain($requested) as $candidate) {
            $messages = $this->messagesFor($candidate);

            if (!array_key_exists($messageId, $messages)) {
                continue;
            }

            return $this->formatter->format($messages[$messageId], $parameters, $candidate);
        }

        throw new InvalidArgumentException(sprintf(
            'The message "%s" is not defined for locale "%s" or its fallbacks.',
            $messageId,
            $requested
        ));
    }

    public function has(string $messageId, ?string $locale = null): bool
    {
        $requested = $locale ?? $this->locale ?? $this->defaultLocale;

        foreach ($this->chain($requested) as $candidate) {
            if (array_key_exists($messageId, $this->messagesFor($candidate))) {
                return true;
            }
        }

        return false;
    }

    public function withLocale(string $locale): self
    {
        return new self(
            $this->loader,
            $this->formatter,
            $this->resolver,
            $this->available,
            $this->defaultLocale,
            $this->domain,
            $locale,
        );
    }

    /**
     * @return list<string>
     */
    private function chain(string $locale): array
    {
        return $this->resolver->fallbackChain($locale, $this->available, $this->defaultLocale);
    }

    /**
     * A locale in the chain that has no compiled catalogue — or no such domain — contributes
     * nothing rather than failing the lookup. A partially translated install is a normal state,
     * and a locale listed as available before its catalogue is compiled must not break every
     * request that mentions it.
     *
     * @return array<string, string>
     */
    private function messagesFor(string $locale): array
    {
        try {
            if (!in_array($this->domain, $this->loader->domains($locale), true)) {
                return [];
            }

            return $this->loader->load($locale, $this->domain);
        } catch (InvalidArgumentException) {
            return [];
        }
    }
}
