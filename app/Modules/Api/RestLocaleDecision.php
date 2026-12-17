<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Http\Response;

/**
 * Immutable locale negotiation result for a REST API request (I18N-009).
 */
final readonly class RestLocaleDecision
{
    public const SOURCE_EXPLICIT = 'explicit';
    public const SOURCE_ACCEPT_LANGUAGE = 'accept-language';
    public const SOURCE_DEFAULT = 'default';
    public const SOURCE_BODY = 'body';

    /**
     * @param list<string> $fallbackChain
     */
    public function __construct(
        public ?string $requestedLocale,
        public string $resolvedLocale,
        public bool $usedFallback,
        public ?string $fallbackFrom,
        public array $fallbackChain,
        public string $source,
    ) {
    }

    /**
     * Return a copy reflecting content-level fallback when the requested locale had no translation.
     */
    public function withContentLocale(string $servedLocale): self
    {
        if (strcasecmp($servedLocale, $this->resolvedLocale) === 0) {
            return $this;
        }

        return new self(
            requestedLocale: $this->requestedLocale,
            resolvedLocale: $servedLocale,
            usedFallback: true,
            fallbackFrom: $this->fallbackFrom ?? $this->resolvedLocale,
            fallbackChain: $this->fallbackChain,
            source: $this->source,
        );
    }

    /**
     * Disclose the resolved locale and any fallback on an HTTP response via Content-Language.
     */
    public function applyToResponse(Response $response, bool $includeVary = true): Response
    {
        $updated = $response->withHeader('Content-Language', $this->resolvedLocale);

        if ($this->usedFallback) {
            $fallbackValue = ($this->fallbackFrom !== null && $this->fallbackFrom !== '')
                ? $this->fallbackFrom
                : 'default';
            $updated = $updated->withHeader('X-Content-Language-Fallback', $fallbackValue);
        }

        if ($includeVary) {
            $existingVary = $updated->headers['Vary'] ?? null;
            if ($existingVary === null) {
                $updated = $updated->withHeader('Vary', 'Accept-Language');
            } else {
                $varyText = is_array($existingVary) ? implode(', ', $existingVary) : $existingVary;
                $tokens = array_map('trim', explode(',', $varyText));
                $hasAcceptLanguage = false;
                foreach ($tokens as $token) {
                    if (strcasecmp($token, 'Accept-Language') === 0) {
                        $hasAcceptLanguage = true;
                        break;
                    }
                }
                if (!$hasAcceptLanguage) {
                    $updated = $updated->withHeader('Vary', $varyText . ', Accept-Language');
                }
            }
        }

        return $updated;
    }
}
