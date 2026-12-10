<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Http\Middleware;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Core\Http\Middleware\ErrorHandlerMiddleware;
use RuntimeException;

#[CoversClass(ErrorHandlerMiddleware::class)]
final class ErrorHandlerMiddlewareTest extends TestCase
{
    private FakeLogger $logger;

    private FakeRedactor $redactor;

    protected function setUp(): void
    {
        $this->logger = new FakeLogger();
        $this->redactor = new FakeRedactor();
    }

    private function middleware(bool $debug = false): ErrorHandlerMiddleware
    {
        return new ErrorHandlerMiddleware($this->logger, $this->redactor, $debug);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    private function request(string $path = '/questions/42', array $headers = [], array $attributes = ['requestId' => 'req-abc-123']): Request
    {
        return new Request(method: 'GET', path: $path, headers: $headers, attributes: $attributes);
    }

    private function failing(string $message): callable
    {
        return static function (Request $request) use ($message): Response {
            throw new RuntimeException($message);
        };
    }

    public function testABrowserGetsAGenericHtmlPageWithARequestId(): void
    {
        $response = $this->middleware()->process($this->request(), $this->failing('boom'));

        self::assertSame(500, $response->status);
        self::assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame('req-abc-123', $response->headers['X-Request-Id']);
        self::assertStringContainsString('Something went wrong', $response->body);
        self::assertStringContainsString('req-abc-123', $response->body);
        self::assertStringContainsString('noindex', $response->body);
    }

    public function testTheHtmlPageNeverLeaksTheExceptionMessageOrAPath(): void
    {
        $response = $this->middleware()->process(
            $this->request(),
            $this->failing('SQLSTATE[42S02] table missing at /var/www/html/app/Core/Database/PdoConnection.php:87')
        );

        self::assertStringNotContainsString('SQLSTATE', $response->body);
        self::assertStringNotContainsString('/var/www', $response->body);
        self::assertStringNotContainsString('PdoConnection', $response->body);
        self::assertStringNotContainsString('stack', strtolower($response->body));
        self::assertStringNotContainsString('boom', $response->body);
    }

    public function testAJsonClientGetsAnRfc9457ProblemDocument(): void
    {
        $response = $this->middleware()->process(
            $this->request(headers: ['accept' => 'application/json']),
            $this->failing('boom')
        );

        self::assertSame('application/problem+json; charset=utf-8', $response->headers['Content-Type']);

        $problem = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($problem);
        self::assertSame('about:blank', $problem['type']);
        self::assertSame('Internal Server Error', $problem['title']);
        self::assertSame(500, $problem['status']);
        self::assertSame('/questions/42', $problem['instance']);
        self::assertSame('req-abc-123', $problem['requestId']);
        self::assertSame('An unexpected error occurred.', $problem['detail'], 'generic in production');
    }

    public function testAnApiPathGetsJsonEvenWhenTheClientDoesNotAskForIt(): void
    {
        $response = $this->middleware()->process($this->request('/api/v1/questions'), $this->failing('boom'));

        self::assertSame('application/problem+json; charset=utf-8', $response->headers['Content-Type']);
    }

    public function testASeededSecretNeverAppearsInTheResponse(): void
    {
        $this->redactor->registerSecret('hunter2');

        $response = $this->middleware()->process(
            $this->request(headers: ['accept' => 'application/json']),
            $this->failing('could not connect with password=hunter2')
        );

        self::assertStringNotContainsString('hunter2', $response->body);
        self::assertStringNotContainsString('password=', $response->body);
    }

    public function testTheErrorIsLoggedWithItsRequestIdPathAndRedactedMessage(): void
    {
        $this->redactor->registerSecret('hunter2');

        $this->middleware()->process(
            $this->request(),
            $this->failing('could not connect with password=hunter2')
        );

        self::assertCount(1, $this->logger->entries);

        $entry = $this->logger->entries[0];

        self::assertSame('error', $entry['level']);
        self::assertSame('req-abc-123', $entry['context']['requestId']);
        self::assertSame('GET', $entry['context']['method']);
        self::assertSame('/questions/42', $entry['context']['path']);
        self::assertSame(RuntimeException::class, $entry['context']['exception']);
        self::assertStringContainsString('[redacted]', (string) $entry['context']['message']);
        self::assertStringNotContainsString('hunter2', (string) $entry['context']['message']);
    }

    public function testASuccessfulResponsePassesThroughUnlogged(): void
    {
        $response = $this->middleware()->process(
            $this->request(),
            static fn (Request $request): Response => new Response(200, 'ok')
        );

        self::assertSame(200, $response->status);
        self::assertSame('ok', $response->body);
        self::assertSame([], $this->logger->entries);
    }

    public function testARequestWithoutAnAssignedIdStillGetsOne(): void
    {
        $response = $this->middleware()->process($this->request(attributes: []), $this->failing('boom'));

        $id = $response->headers['X-Request-Id'];

        self::assertIsString($id);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $id);
        self::assertStringContainsString($id, $response->body);
    }

    public function testAnAssignedIdIsEscapedInHtml(): void
    {
        $response = $this->middleware()->process(
            $this->request(attributes: ['requestId' => '<script>alert(1)</script>']),
            $this->failing('boom')
        );

        self::assertStringNotContainsString('<script>', $response->body);
        self::assertStringContainsString('&lt;script&gt;', $response->body);
    }

    public function testDebugModeAddsTheRedactedMessageToTheJsonDetail(): void
    {
        $this->redactor->registerSecret('hunter2');

        $response = $this->middleware(debug: true)->process(
            $this->request(headers: ['accept' => 'application/json']),
            $this->failing('failed with hunter2')
        );

        $problem = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($problem);
        self::assertStringContainsString('[redacted]', (string) $problem['detail']);
        self::assertStringNotContainsString('hunter2', (string) $problem['detail']);
    }

    public function testABrokenLoggerDoesNotPreventTheErrorResponse(): void
    {
        $middleware = new ErrorHandlerMiddleware(new FakeLogger(throwOnLog: true), $this->redactor);

        $response = $middleware->process($this->request(), $this->failing('boom'));

        self::assertSame(500, $response->status);
        self::assertStringContainsString('Something went wrong', $response->body);
    }

    public function testA500IsNotCacheable(): void
    {
        $response = $this->middleware()->process($this->request(), $this->failing('boom'));

        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
    }
}
