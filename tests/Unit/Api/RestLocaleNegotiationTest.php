<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Localization\LocaleNegotiator;
use QuestionAnswer\Modules\Api\ApiV1JsonResponder;
use QuestionAnswer\Modules\Api\RestLocaleDecision;
use QuestionAnswer\Modules\Api\RestLocaleNegotiator;

/**
 * Positive and fail-closed negative tests for REST locale negotiation (I18N-009).
 */
final class RestLocaleNegotiationTest extends TestCase
{
    private RestLocaleNegotiator $negotiator;

    protected function setUp(): void
    {
        $this->negotiator = new RestLocaleNegotiator(
            resolver: new LocaleNegotiator(),
            availableLocales: ['en', 'de', 'fr', 'ar'],
            defaultLocale: 'en',
        );
    }

    public function testReadEndpointUsesExplicitLocaleOverAcceptLanguage(): void
    {
        $request = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            query: ['locale' => 'de'],
            headers: ['accept-language' => 'fr-FR,fr;q=0.9,en;q=0.8'],
        );

        $seenLocale = null;
        $response = $this->negotiator->handle($request, static function (Request $req) use (&$seenLocale): Response {
            $seenLocale = $req->attribute(RestLocaleNegotiator::ATTR_LOCALE);

            return (new ApiV1JsonResponder())->json(['data' => []]);
        });

        self::assertSame(200, $response->status);
        self::assertSame('de', $seenLocale);
        self::assertSame('de', $response->headers['Content-Language'] ?? null);
        self::assertSame('Accept-Language', $response->headers['Vary'] ?? null);
        self::assertArrayNotHasKey('X-Content-Language-Fallback', $response->headers);
    }

    public function testReadEndpointNegotiatesAcceptLanguageWhenExplicitLocaleIsAbsent(): void
    {
        $request = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            headers: ['accept-language' => 'fr-FR, fr;q=0.9, en;q=0.5'],
        );

        $decision = $this->negotiator->negotiateRead($request);
        self::assertSame('fr', $decision->resolvedLocale);
        self::assertTrue($decision->usedFallback);
        self::assertSame('fr-FR', $decision->fallbackFrom);
        self::assertSame(RestLocaleDecision::SOURCE_ACCEPT_LANGUAGE, $decision->source);

        $response = $this->negotiator->handle($request, static fn (): Response => (new ApiV1JsonResponder())->json(['data' => []]));
        self::assertSame('fr', $response->headers['Content-Language'] ?? null);
        self::assertSame('fr-FR', $response->headers['X-Content-Language-Fallback'] ?? null);
        self::assertSame('Accept-Language', $response->headers['Vary'] ?? null);
    }

    public function testReadEndpointDisclosesFallbackWhenExplicitLocaleFallsBackToLanguageOrDefault(): void
    {
        $regionalRequest = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            query: ['locale' => 'de-AT'],
        );

        $regionalResponse = $this->negotiator->handle(
            $regionalRequest,
            static fn (): Response => (new ApiV1JsonResponder())->json(['data' => []]),
        );

        self::assertSame('de', $regionalResponse->headers['Content-Language'] ?? null);
        self::assertSame('de-AT', $regionalResponse->headers['X-Content-Language-Fallback'] ?? null);

        $unsupportedRequest = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            headers: ['accept-language' => 'ja-JP, ja;q=0.9'],
        );

        $unsupportedResponse = $this->negotiator->handle(
            $unsupportedRequest,
            static fn (): Response => (new ApiV1JsonResponder())->json(['data' => []]),
        );

        self::assertSame('en', $unsupportedResponse->headers['Content-Language'] ?? null);
        self::assertSame('ja-JP', $unsupportedResponse->headers['X-Content-Language-Fallback'] ?? null);
    }

    public function testContentLevelFallbackDisclosesServedLocaleInContentLanguage(): void
    {
        $request = new Request(method: 'GET', path: '/api/v1/questions/q-1', query: ['locale' => 'fr']);
        $decision = $this->negotiator->negotiateRead($request);
        self::assertFalse($decision->usedFallback);

        $fallbackDecision = $decision->withContentLocale('en');
        $response = $fallbackDecision->applyToResponse((new ApiV1JsonResponder())->json(['data' => ['id' => 'q-1']]));

        self::assertSame('en', $response->headers['Content-Language'] ?? null);
        self::assertSame('fr', $response->headers['X-Content-Language-Fallback'] ?? null);
    }

    public function testWriteEndpointAcceptsExplicitEnabledLocaleInBody(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            body: json_encode(['title' => 'Frage', 'body' => 'Inhalt', 'locale' => 'de'], JSON_THROW_ON_ERROR),
        );

        $seenLocale = null;
        $response = $this->negotiator->handle($request, static function (Request $req) use (&$seenLocale): Response {
            $seenLocale = $req->attribute(RestLocaleNegotiator::ATTR_LOCALE);

            return (new ApiV1JsonResponder())->json(['data' => ['id' => 'q-2']], 201);
        });

        self::assertSame(201, $response->status);
        self::assertSame('de', $seenLocale);
        self::assertSame('de', $response->headers['Content-Language'] ?? null);
        self::assertArrayNotHasKey('X-Content-Language-Fallback', $response->headers);
    }

    public function testFailClosedWriteEndpointRejectsMissingLocaleWith422ProblemDocument(): void
    {
        $request = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            headers: ['accept-language' => 'de'],
            body: json_encode(['title' => 'Missing locale', 'body' => 'Body'], JSON_THROW_ON_ERROR),
        );

        $handlerCalled = false;
        $response = $this->negotiator->handle($request, static function () use (&$handlerCalled): Response {
            $handlerCalled = true;

            return new Response(201);
        });

        self::assertFalse($handlerCalled);
        self::assertSame(422, $response->status);
        self::assertSame('application/problem+json; charset=utf-8', $response->headers['Content-Type'] ?? null);

        /** @var array<string, mixed> $problem */
        $problem = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(422, $problem['status']);
        self::assertIsArray($problem['errors']);
        self::assertArrayHasKey('locale', $problem['errors']);
    }

    public function testFailClosedWriteEndpointRejectsUnsupportedOrControlCharacterLocale(): void
    {
        $unsupported = new Request(
            method: 'PATCH',
            path: '/api/v1/questions/q-1',
            body: json_encode(['title' => 'Updated', 'locale' => 'xx'], JSON_THROW_ON_ERROR),
        );

        $respUnsupported = $this->negotiator->handle($unsupported, static fn (): Response => new Response(200));
        self::assertSame(422, $respUnsupported->status);

        $injected = new Request(
            method: 'POST',
            path: '/api/v1/questions',
            body: json_encode(['title' => 'Injected', 'locale' => "en\r\nX-Evil: 1"], JSON_THROW_ON_ERROR),
        );

        $respInjected = $this->negotiator->handle($injected, static fn (): Response => new Response(201));
        self::assertSame(422, $respInjected->status);
    }

    public function testFailClosedReadEndpointRejectsMalformedOrArrayQueryLocale(): void
    {
        $malformed = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            query: ['locale' => "en\r\nX-Split: 1"],
        );

        $respMalformed = $this->negotiator->handle($malformed, static fn (): Response => new Response(200));
        self::assertSame(400, $respMalformed->status);
        self::assertSame('application/problem+json; charset=utf-8', $respMalformed->headers['Content-Type'] ?? null);

        $arrayLocale = new Request(
            method: 'GET',
            path: '/api/v1/questions',
            query: ['locale' => ['en', 'de']],
        );

        $respArray = $this->negotiator->handle($arrayLocale, static fn (): Response => new Response(200));
        self::assertSame(400, $respArray->status);
    }
}
