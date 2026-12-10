<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http\Middleware;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Http\Middleware\LocaleMiddleware;
use QuestionAnswer\Core\Http\MiddlewareRunner;
use QuestionAnswer\Core\Localization\CompiledCatalogueLoader;
use QuestionAnswer\Core\Localization\IcuMessageFormatter;
use QuestionAnswer\Core\Localization\IcuTranslator;
use QuestionAnswer\Core\Localization\LocaleNegotiator;

#[CoversClass(LocaleMiddleware::class)]
final class LocaleMiddlewareTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const AVAILABLE = ['en', 'de-DE'];

    private function middleware(): LocaleMiddleware
    {
        $catalogues = [
            'en' => ['default' => [
                'error.not_found' => 'The requested resource could not be found.',
                'greeting' => 'Hello {name}',
            ]],
            'de-DE' => ['default' => [
                'error.not_found' => 'Die angeforderte Ressource wurde nicht gefunden.',
                'greeting' => 'Hallo {name}',
            ]],
        ];

        return new LocaleMiddleware(
            new LocaleNegotiator(),
            new IcuTranslator(
                new CompiledCatalogueLoader($catalogues),
                new IcuMessageFormatter(preferIntl: false),
                new LocaleNegotiator(),
                self::AVAILABLE,
                'en',
            ),
            self::AVAILABLE,
            'en',
        );
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $query
     */
    private function request(string $path = '/questions', array $headers = [], array $query = []): Request
    {
        return new Request(method: 'GET', path: $path, headers: $headers, query: $query);
    }

    /**
     * @return array{0: Response, 1: Request|null}
     */
    private function dispatch(LocaleMiddleware $middleware, Request $request, ?int $status = 200): array
    {
        $seen = null;

        $response = $middleware->process($request, static function (Request $bound) use (&$seen, $status): Response {
            $seen = $bound;

            return new Response($status ?? 200, 'downstream');
        });

        return [$response, $seen];
    }

    public function testWithoutAPrefixTheDefaultLocaleIsBound(): void
    {
        [$response, $bound] = $this->dispatch($this->middleware(), $this->request());

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('en', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE));
        self::assertSame('/questions', $bound->path, 'no prefix means the path is untouched');
        self::assertSame('en', $response->headers['Content-Language']);
        self::assertSame('Accept-Language', $response->headers['Vary']);
    }

    public function testALocalePrefixIsBoundAndStripped(): void
    {
        [$response, $bound] = $this->dispatch($this->middleware(), $this->request('/de-DE/questions/42'));

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('de-DE', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE));
        self::assertSame('/questions/42', $bound->path, 'the route table holds one path per route, not per locale');
        self::assertSame('de-DE', $response->headers['Content-Language']);
    }

    public function testALanguageOnlyPrefixAddressesTheRegionalLocale(): void
    {
        [, $bound] = $this->dispatch($this->middleware(), $this->request('/de/questions'));

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('de-DE', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE));
        self::assertSame('/questions', $bound->path);
    }

    public function testAPrefixOfJustTheLocaleAddressesTheRoot(): void
    {
        [, $bound] = $this->dispatch($this->middleware(), $this->request('/de-DE'));

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('/', $bound->path);
    }

    public function testAnUnknownLocalePrefixReturns404WithoutReachingTheRoute(): void
    {
        $called = false;

        $response = $this->middleware()->process($this->request('/fr/questions'), static function (Request $bound) use (&$called): Response {
            $called = true;

            return new Response(200, 'should not happen');
        });

        self::assertSame(404, $response->status);
        self::assertFalse($called, 'a prefix that lies about the locale must not serve the page');
        self::assertSame('The requested resource could not be found.', $response->body);
        self::assertSame('en', $response->headers['Content-Language'], 'the 404 is served in the default locale');
    }

    public function testAPathThatIsNotLocaleShapedPassesThrough(): void
    {
        [$response, $bound] = $this->dispatch($this->middleware(), $this->request('/api/v1/questions'), 200);

        self::assertSame(200, $response->status);
        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('/api/v1/questions', $bound->path, '/api is three letters and is not a locale prefix');
        self::assertSame('en', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE));
    }

    public function testTheAcceptLanguageHeaderDecidesWhenThereIsNoPrefix(): void
    {
        [, $bound] = $this->dispatch($this->middleware(), $this->request('/questions', ['accept-language' => 'de-DE,de;q=0.9']));

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('de-DE', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE));
    }

    public function testAnExplicitQueryValueWinsOverTheHeader(): void
    {
        [, $bound] = $this->dispatch(
            $this->middleware(),
            $this->request('/questions', ['accept-language' => 'en'], ['locale' => 'de-DE'])
        );

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('de-DE', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE));
    }

    public function testThePrefixWinsOverTheHeader(): void
    {
        [, $bound] = $this->dispatch($this->middleware(), $this->request('/de-DE/questions', ['accept-language' => 'en']));

        self::assertInstanceOf(Request::class, $bound);
        self::assertSame('de-DE', $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE), 'a shared URL must survive another visitors browser language');
    }

    public function testABoundTranslatorIsAvailableToTheRoute(): void
    {
        [, $bound] = $this->dispatch($this->middleware(), $this->request('/de-DE/questions'));

        self::assertInstanceOf(Request::class, $bound);
        $translator = $bound->attribute(LocaleMiddleware::ATTRIBUTE_TRANSLATOR);

        self::assertInstanceOf(\QuestionAnswer\Contracts\Localization\Translator::class, $translator);
        self::assertSame('Hallo Ada', $translator->translate('greeting', ['name' => 'Ada']));
    }

    public function testTheDownstreamResponseIsPreserved(): void
    {
        [$response] = $this->dispatch($this->middleware(), $this->request(), 201);

        self::assertSame(201, $response->status);
        self::assertSame('downstream', $response->body);
    }

    public function testTheMiddlewareRunsInsideTheCompiledPipeline(): void
    {
        $seen = null;

        $runner = new MiddlewareRunner(
            ['web' => [['stage' => 'locale', 'middleware' => $this->middleware()]]],
            static fn (\Throwable $e, Request $r, string $g): Response => new Response(500),
        );

        $response = $runner->run(
            $this->request('/de-DE/questions'),
            'web',
            static function (Request $bound) use (&$seen): Response {
                $seen = $bound->attribute(LocaleMiddleware::ATTRIBUTE_LOCALE);

                return new Response(200, 'ok');
            }
        );

        self::assertSame(200, $response->status);
        self::assertSame('de-DE', $seen);
        self::assertSame('de-DE', $response->headers['Content-Language']);
    }
}
