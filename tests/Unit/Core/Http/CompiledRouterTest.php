<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\RouteMatch;
use QuestionAnswer\Core\Http\CompiledRouter;

#[CoversClass(CompiledRouter::class)]
final class CompiledRouterTest extends TestCase
{
    /**
     * @param list<array{methods: list<string>, path: string, name: string, handler: string, group?: string, queryBudget?: int, cacheable?: bool}> $routes
     */
    private function router(array $routes): CompiledRouter
    {
        return CompiledRouter::fromRoutes($routes);
    }

    /**
     * @return list<array{methods: list<string>, path: string, name: string, handler: string, group?: string, queryBudget?: int, cacheable?: bool}>
     */
    private function routes(): array
    {
        return [
            ['methods' => ['GET'], 'path' => '/', 'name' => 'home', 'handler' => 'Home::index'],
            ['methods' => ['GET'], 'path' => '/questions/{id:int}', 'name' => 'question.show', 'handler' => 'Question::show'],
            ['methods' => ['GET'], 'path' => '/topics/{slug:slug}', 'name' => 'topic.show', 'handler' => 'Topic::show'],
            ['methods' => ['GET'], 'path' => '/{locale:locale}/about', 'name' => 'about', 'handler' => 'Page::about'],
            ['methods' => ['GET', 'POST'], 'path' => '/questions/{id:int}/answers', 'name' => 'answer.store', 'handler' => 'Answer::store', 'group' => 'api', 'queryBudget' => 3, 'cacheable' => true],
        ];
    }

    public function testALiteralPathIsAnArrayLookup(): void
    {
        $match = $this->router($this->routes())->match('GET', '/');

        self::assertInstanceOf(RouteMatch::class, $match);
        self::assertSame('home', $match->name);
        self::assertSame([], $match->parameters);
    }

    public function testAnIntegerParameterIsCast(): void
    {
        $match = $this->router($this->routes())->match('GET', '/questions/42');

        self::assertInstanceOf(RouteMatch::class, $match);
        self::assertSame(['id' => 42], $match->parameters);
    }

    public function testANonNumericValueDoesNotMatchAnIntegerRoute(): void
    {
        self::assertNull($this->router($this->routes())->match('GET', '/questions/abc'));
    }

    public function testASlugRouteAcceptsAHyphenatedSlug(): void
    {
        $match = $this->router($this->routes())->match('GET', '/topics/how-to-ask');

        self::assertInstanceOf(RouteMatch::class, $match);
        self::assertSame(['slug' => 'how-to-ask'], $match->parameters);
    }

    public function testALocaleRouteAcceptsATagAndRejectsProse(): void
    {
        $router = $this->router($this->routes());

        self::assertInstanceOf(RouteMatch::class, $router->match('GET', '/de/about'));
        self::assertInstanceOf(RouteMatch::class, $router->match('GET', '/zh-Hant-TW/about'));
        self::assertNull($router->match('GET', '/not-a-locale/about'));
    }

    public function testAMethodMismatchMatchesNothingButReportsTheAllowedMethods(): void
    {
        $router = $this->router($this->routes());

        self::assertNull($router->match('DELETE', '/questions/42'));
        self::assertSame(['GET', 'HEAD'], $router->allowedMethods('/questions/42'));
    }

    public function testAnUnknownPathReportsNoAllowedMethods(): void
    {
        $router = $this->router($this->routes());

        self::assertNull($router->match('GET', '/nowhere'));
        self::assertSame([], $router->allowedMethods('/nowhere'));
    }

    public function testHeadFallsBackToTheGetRoute(): void
    {
        $match = $this->router($this->routes())->match('HEAD', '/questions/42');

        self::assertInstanceOf(RouteMatch::class, $match);
        self::assertSame('question.show', $match->name);
    }

    public function testTrailingAndDoubleSlashesAreNormalised(): void
    {
        $router = $this->router($this->routes());

        self::assertInstanceOf(RouteMatch::class, $router->match('GET', '/questions/42/'));
        self::assertInstanceOf(RouteMatch::class, $router->match('GET', '//questions//42'));
        self::assertInstanceOf(RouteMatch::class, $router->match('GET', '/'));
    }

    public function testRouteMetadataIsCarriedIntoTheMatch(): void
    {
        $match = $this->router($this->routes())->match('POST', '/questions/7/answers');

        self::assertInstanceOf(RouteMatch::class, $match);
        self::assertSame('api', $match->group);
        self::assertSame(3, $match->queryBudget);
        self::assertTrue($match->cacheable);
        self::assertSame('Answer::store', $match->handler);
    }

    public function testTheMethodListIsCaseInsensitive(): void
    {
        self::assertInstanceOf(RouteMatch::class, $this->router($this->routes())->match('post', '/questions/7/answers'));
    }

    public function testADuplicateLiteralRouteIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates');

        $this->router([
            ['methods' => ['GET'], 'path' => '/', 'name' => 'a', 'handler' => 'A::x'],
            ['methods' => ['GET'], 'path' => '/', 'name' => 'b', 'handler' => 'B::x'],
        ]);
    }

    public function testADuplicateDynamicRouteIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->router([
            ['methods' => ['GET'], 'path' => '/questions/{id:int}', 'name' => 'a', 'handler' => 'A::x'],
            ['methods' => ['GET'], 'path' => '/questions/{post:int}', 'name' => 'b', 'handler' => 'B::x'],
        ]);
    }

    public function testTheSamePathWithADifferentMethodIsAllowed(): void
    {
        $router = $this->router([
            ['methods' => ['GET'], 'path' => '/questions/{id:int}', 'name' => 'show', 'handler' => 'Q::show'],
            ['methods' => ['DELETE'], 'path' => '/questions/{id:int}', 'name' => 'destroy', 'handler' => 'Q::destroy'],
        ]);

        self::assertSame('show', $router->match('GET', '/questions/1')?->name);
        self::assertSame('destroy', $router->match('DELETE', '/questions/1')?->name);
        self::assertSame(['DELETE', 'GET', 'HEAD'], $router->allowedMethods('/questions/1'));
    }

    public function testAnUnknownParameterTypeIsRejectedAtCompileTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown parameter type');

        $this->router([['methods' => ['GET'], 'path' => '/x/{id:uuid}', 'name' => 'a', 'handler' => 'A::x']]);
    }

    public function testADuplicateParameterNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('twice');

        $this->router([['methods' => ['GET'], 'path' => '/x/{id:int}/{id:int}', 'name' => 'a', 'handler' => 'A::x']]);
    }

    public function testANonRootRelativePathIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->router([['methods' => ['GET'], 'path' => 'questions/42', 'name' => 'a', 'handler' => 'A::x']]);
    }

    public function testARouteWithNoMethodIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->router([['methods' => [], 'path' => '/x', 'name' => 'a', 'handler' => 'A::x']]);
    }

    public function testARegexMetacharacterInALiteralSegmentIsEscaped(): void
    {
        $router = $this->router([
            ['methods' => ['GET'], 'path' => '/a.b+c', 'name' => 'literal', 'handler' => 'A::x'],
        ]);

        self::assertInstanceOf(RouteMatch::class, $router->match('GET', '/a.b+c'));
        self::assertNull($router->match('GET', '/aXb+c'), 'the dot is literal, not a wildcard');
    }
}
