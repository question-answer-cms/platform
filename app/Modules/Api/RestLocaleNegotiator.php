<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use InvalidArgumentException;
use JsonException;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Localization\LocaleResolver;

/**
 * REST API locale negotiator and write-locale validator (I18N-009).
 *
 * - Read endpoints (GET/HEAD): accept an explicit ?locale query parameter, otherwise
 *   negotiate Accept-Language through LocaleResolver, and disclose the resolved locale
 *   and any fallback via Content-Language (and X-Content-Language-Fallback when falling back).
 * - Write endpoints (POST/PUT/PATCH): require an explicit, valid, enabled locale in the
 *   JSON request body and fail closed with a 422 RFC 9457 validation error when missing.
 */
final class RestLocaleNegotiator
{
    public const ATTR_LOCALE = 'locale';
    public const ATTR_DECISION = 'localeDecision';

    private const PROBLEM_VALIDATION = 'https://questionanswer.dev/problems/validation-error';
    private const PROBLEM_INVALID_LOCALE = 'https://questionanswer.dev/problems/invalid-locale';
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
     * Negotiate locale for a read request (explicit ?locale first, then Accept-Language, then default).
     *
     * @throws ApiProblemException When the explicit ?locale parameter is malformed or contains control bytes.
     */
    public function negotiateRead(Request $request): RestLocaleDecision
    {
        $explicit = $this->extractExplicitQueryLocale($request);
        $acceptLanguage = $request->header('Accept-Language');

        $resolved = $this->resolver->resolve(
            $explicit,
            $acceptLanguage,
            $this->availableLocales,
            $this->defaultLocale,
        );

        $chain = $this->resolver->fallbackChain($resolved, $this->availableLocales, $this->defaultLocale);

        if ($explicit !== null) {
            $usedFallback = strcasecmp($explicit, $resolved) !== 0;

            return new RestLocaleDecision(
                requestedLocale: $explicit,
                resolvedLocale: $resolved,
                usedFallback: $usedFallback,
                fallbackFrom: $usedFallback ? $explicit : null,
                fallbackChain: $chain,
                source: RestLocaleDecision::SOURCE_EXPLICIT,
            );
        }

        $primaryAccepted = $this->primaryAcceptedTag($acceptLanguage);
        if ($primaryAccepted !== null) {
            $usedFallback = strcasecmp($primaryAccepted, $resolved) !== 0;

            return new RestLocaleDecision(
                requestedLocale: $primaryAccepted,
                resolvedLocale: $resolved,
                usedFallback: $usedFallback,
                fallbackFrom: $usedFallback ? $primaryAccepted : null,
                fallbackChain: $chain,
                source: RestLocaleDecision::SOURCE_ACCEPT_LANGUAGE,
            );
        }

        return new RestLocaleDecision(
            requestedLocale: null,
            resolvedLocale: $resolved,
            usedFallback: false,
            fallbackFrom: null,
            fallbackChain: $chain,
            source: RestLocaleDecision::SOURCE_DEFAULT,
        );
    }

    /**
     * Validate that a write request declares an explicit, valid, enabled locale in its JSON payload.
     *
     * @throws ApiProblemException With HTTP 422 RFC 9457 ProblemDocument when missing, invalid, or unsupported.
     */
    public function requireWriteLocale(Request $request): RestLocaleDecision
    {
        $payload = $this->decodeJsonObject($request->body);
        if ($payload === null) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'Write requests must provide a JSON object containing a valid locale.',
                extensions: ['errors' => ['locale' => 'The locale field is required.']],
            ));
        }

        if (!array_key_exists('locale', $payload) || !is_string($payload['locale'])) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'The locale field is required for write requests.',
                extensions: ['errors' => ['locale' => 'The locale field is required.']],
            ));
        }

        $rawLocale = trim($payload['locale']);
        if ($rawLocale === '' || !$this->isValidLocaleSyntax($rawLocale)) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: 'The locale field must be a valid BCP 47 language tag.',
                extensions: ['errors' => ['locale' => 'Invalid locale format.']],
            ));
        }

        $matched = $this->findAvailableCaseInsensitive($rawLocale);
        if ($matched === null) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_VALIDATION,
                title: 'Validation Failed',
                status: 422,
                detail: sprintf('The locale "%s" is not enabled on this site.', $rawLocale),
                extensions: [
                    'errors' => ['locale' => 'Unsupported locale.'],
                    'availableLocales' => $this->availableLocales,
                ],
            ));
        }

        return new RestLocaleDecision(
            requestedLocale: $matched,
            resolvedLocale: $matched,
            usedFallback: false,
            fallbackFrom: null,
            fallbackChain: $this->resolver->fallbackChain($matched, $this->availableLocales, $this->defaultLocale),
            source: RestLocaleDecision::SOURCE_BODY,
        );
    }

    /**
     * Middleware-style handler applying read negotiation or write validation and Content-Language headers.
     *
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response
    {
        $method = strtoupper($request->method);
        $isWrite = in_array($method, ['POST', 'PUT', 'PATCH'], true);

        try {
            $decision = $isWrite
                ? $this->requireWriteLocale($request)
                : $this->negotiateRead($request);
        } catch (ApiProblemException $e) {
            return $e->problem->toResponse($e->headers);
        }

        $enriched = $request
            ->withAttribute(self::ATTR_LOCALE, $decision->resolvedLocale)
            ->withAttribute(self::ATTR_DECISION, $decision);

        $response = $next($enriched);

        return $decision->applyToResponse($response, includeVary: !$isWrite);
    }

    private function extractExplicitQueryLocale(Request $request): ?string
    {
        if (!array_key_exists('locale', $request->query)) {
            return null;
        }

        $raw = $request->query['locale'];
        if (!is_string($raw)) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_INVALID_LOCALE,
                title: 'Bad Request',
                status: 400,
                detail: 'The locale query parameter must be a single string.',
            ));
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (!$this->isValidLocaleSyntax($trimmed)) {
            throw new ApiProblemException(new ProblemDocument(
                type: self::PROBLEM_INVALID_LOCALE,
                title: 'Bad Request',
                status: 400,
                detail: 'The locale query parameter must be a valid BCP 47 language tag.',
            ));
        }

        return $trimmed;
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

    private function findAvailableCaseInsensitive(string $tag): ?string
    {
        foreach ($this->availableLocales as $available) {
            if (strcasecmp($available, $tag) === 0) {
                return $available;
            }
        }

        return null;
    }

    private function primaryAcceptedTag(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $bestTag = null;
        $bestQ = -1.0;

        foreach (explode(',', $header) as $part) {
            $segments = array_map('trim', explode(';', trim($part)));
            $tag = $segments[0];
            if ($tag === '' || $tag === '*' || !$this->isValidLocaleSyntax($tag)) {
                continue;
            }

            $q = 1.0;
            foreach (array_slice($segments, 1) as $param) {
                if (preg_match('/^q\s*=\s*([0-9]+(?:\.[0-9]+)?)$/i', $param, $m) === 1) {
                    $q = max(0.0, min(1.0, (float) $m[1]));
                }
            }

            if ($q <= 0.0) {
                continue;
            }

            if ($q > $bestQ) {
                $bestQ = $q;
                $bestTag = $tag;
            }
        }

        return $bestTag;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonObject(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
