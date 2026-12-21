<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Localization\LocaleResolver;

/**
 * MCP locale negotiation and fallback disclosure helper (MCP-002, I18N-009).
 */
final class McpLocaleContext
{
    private const LOCALE_TAG_PATTERN = '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}$/';
    private const MAX_TAG_LENGTH = 35;

    /** @var list<string> */
    private readonly array $availableLocales;

    private readonly string $defaultLocale;

    /**
     * @param list<string> $availableLocales
     */
    public function __construct(
        private readonly LocaleResolver $resolver,
        array $availableLocales,
        string $defaultLocale,
    ) {
        if ($availableLocales === [] || !in_array($defaultLocale, $availableLocales, true)) {
            throw new InvalidArgumentException('Default locale must be present in available locales.');
        }

        $this->availableLocales = $availableLocales;
        $this->defaultLocale = $defaultLocale;
    }

    /**
     * Resolve locale from an explicit MCP tool/resource argument, falling back to
     * Accept-Language and the site default, and return I18N-009 disclosure metadata.
     *
     * @return array{
     *     requestedLocale: ?string,
     *     resolvedLocale: string,
     *     usedFallback: bool,
     *     fallbackFrom: ?string,
     *     fallbackChain: list<string>,
     *     translationStatus: string
     * }
     */
    public function resolve(?string $explicitLocale, Request $request): array
    {
        $normalizedExplicit = null;

        if ($explicitLocale !== null) {
            $trimmed = trim($explicitLocale);

            if ($trimmed !== '') {
                if (!$this->isValidLocaleSyntax($trimmed)) {
                    throw new McpRpcException(
                        McpProtocol::ERROR_INVALID_PARAMS,
                        'Parameter "locale" must be a valid BCP 47 language tag.',
                    );
                }

                $normalizedExplicit = $trimmed;
            }
        }

        $acceptLanguage = $request->header('accept-language');
        $resolved = $this->resolver->resolve(
            $normalizedExplicit,
            $acceptLanguage,
            $this->availableLocales,
            $this->defaultLocale,
        );
        $chain = $this->resolver->fallbackChain($resolved, $this->availableLocales, $this->defaultLocale);

        if ($normalizedExplicit !== null) {
            $usedFallback = strcasecmp($normalizedExplicit, $resolved) !== 0;

            return [
                'requestedLocale' => $normalizedExplicit,
                'resolvedLocale' => $resolved,
                'usedFallback' => $usedFallback,
                'fallbackFrom' => $usedFallback ? $normalizedExplicit : null,
                'fallbackChain' => $chain,
                'translationStatus' => $usedFallback ? 'fallback' : 'exact',
            ];
        }

        return [
            'requestedLocale' => null,
            'resolvedLocale' => $resolved,
            'usedFallback' => false,
            'fallbackFrom' => null,
            'fallbackChain' => $chain,
            'translationStatus' => 'default',
        ];
    }

    /**
     * Disclose whether a returned record's actual locale fell back from the requested/resolved locale.
     *
     * @param array{
     *     requestedLocale: ?string,
     *     resolvedLocale: string,
     *     usedFallback: bool,
     *     fallbackFrom: ?string,
     *     fallbackChain: list<string>,
     *     translationStatus: string
     * } $negotiated
     *
     * @return array{
     *     requestedLocale: ?string,
     *     resolvedLocale: string,
     *     contentLocale: string,
     *     usedFallback: bool,
     *     fallbackFrom: ?string,
     *     fallbackChain: list<string>,
     *     translationStatus: string
     * }
     */
    public function discloseForContent(array $negotiated, string $contentLocale, string $recordTranslationStatus): array
    {
        $contentFellBack = strcasecmp($contentLocale, $negotiated['resolvedLocale']) !== 0;
        $usedFallback = $negotiated['usedFallback'] || $contentFellBack;
        $fallbackFrom = $negotiated['fallbackFrom']
            ?? ($contentFellBack ? ($negotiated['requestedLocale'] ?? $negotiated['resolvedLocale']) : null);

        return [
            'requestedLocale' => $negotiated['requestedLocale'],
            'resolvedLocale' => $contentLocale,
            'contentLocale' => $contentLocale,
            'usedFallback' => $usedFallback,
            'fallbackFrom' => $fallbackFrom,
            'fallbackChain' => $negotiated['fallbackChain'],
            'translationStatus' => $usedFallback ? 'fallback' : $recordTranslationStatus,
        ];
    }

    private function isValidLocaleSyntax(string $tag): bool
    {
        if (strlen($tag) > self::MAX_TAG_LENGTH) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $tag) === 1) {
            return false;
        }

        return preg_match(self::LOCALE_TAG_PATTERN, $tag) === 1;
    }
}
