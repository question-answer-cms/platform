<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Rendering\ContextualEscaper;

#[CoversClass(ContextualEscaper::class)]
final class ContextualEscaperTest extends TestCase
{
    /**
     * Payloads that break naive escaping. Each sink must neutralise every one of them.
     *
     * @return iterable<string, array{string}>
     */
    public static function xssPayloads(): iterable
    {
        yield 'script element' => ['<script>alert(1)</script>'];
        yield 'img with handler' => ['"><img src=x onerror=alert(1)>'];
        yield 'single-quote attribute break' => ["' onmouseover='alert(1)"];
        yield 'closing tag reuse' => ['</title><script>alert(1)</script>'];
        yield 'entity that decodes to markup' => ['&lt;script&gt;alert(1)&lt;/script&gt;'];
        yield 'backtick handler' => ['`onmouseover=alert(1)`'];
        yield 'null byte' => ["a\x00b"];
    }

    #[DataProvider('xssPayloads')]
    public function testHtmlNeutralisesMarkup(string $payload): void
    {
        $escaped = (new ContextualEscaper())->html($payload);

        self::assertStringNotContainsString('<', $escaped);
        self::assertStringNotContainsString('>', $escaped);
    }

    #[DataProvider('xssPayloads')]
    public function testAttrNeutralisesQuotes(string $payload): void
    {
        $escaped = (new ContextualEscaper())->attr($payload);

        self::assertStringNotContainsString('"', $escaped);
        self::assertStringNotContainsString("'", $escaped);
        self::assertStringNotContainsString('<', $escaped);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dangerousUrls(): iterable
    {
        yield 'javascript scheme' => ['javascript:alert(1)', ''];
        yield 'mixed-case javascript' => ['JaVaScRiPt:alert(1)', ''];
        yield 'tab inside scheme' => ["java\tscript:alert(1)", ''];
        yield 'leading space' => [' javascript:alert(1)', ''];
        yield 'data url' => ['data:text/html;base64,PHNjcmlwdD4=', ''];
        yield 'vbscript' => ['vbscript:msgbox(1)', ''];
        yield 'protocol-relative' => ['//evil.example/x', ''];
        yield 'backslash trick' => ['\\\\evil.example', ''];
    }

    #[DataProvider('dangerousUrls')]
    public function testUrlRefusesADangerousScheme(string $url, string $expected): void
    {
        self::assertSame($expected, (new ContextualEscaper())->url($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeUrls(): iterable
    {
        yield 'https' => ['https://example.com/questions/42?tab=answers'];
        yield 'http' => ['http://example.com/'];
        yield 'mailto' => ['mailto:hello@example.com'];
        yield 'root relative' => ['/questions/42'];
    }

    #[DataProvider('safeUrls')]
    public function testUrlKeepsAnAllowedUrl(string $url): void
    {
        self::assertNotSame('', (new ContextualEscaper())->url($url));
    }

    public function testUrlEscapesQuotesInAKeptValue(): void
    {
        $escaped = (new ContextualEscaper())->url('https://example.com/?q="onx="');

        self::assertStringNotContainsString('"', $escaped);
    }

    public function testJsonLdCannotBreakOutOfItsScriptElement(): void
    {
        $json = (new ContextualEscaper())->jsonLd([
            'name' => '</script><script>alert(1)</script>',
            'url' => 'https://example.com/?a=1&b=2',
        ]);

        self::assertStringNotContainsString('</script', $json);
        self::assertStringNotContainsString('<script', $json);
        self::assertStringContainsString('\u003C', $json, 'the tag characters are JSON-escaped');
    }

    public function testJsonLdEncodesUnicodeWithoutBreakingTheEscapes(): void
    {
        $json = (new ContextualEscaper())->jsonLd(['name' => 'Ünïcode — 名前']);

        self::assertStringContainsString('Ünïcode', $json);
        self::assertStringNotContainsString('\u', $json);
    }

    public function testTheEscaperNeverThrowsOnHostileInput(): void
    {
        $escaper = new ContextualEscaper();
        $hostile = "\x00\x01\x02<img src=x onerror=alert(1)>\xff\xfe";

        self::assertStringNotContainsString('<', $escaper->html($hostile));
        self::assertStringNotContainsString('<', $escaper->attr($hostile));
        self::assertSame('', $escaper->url($hostile), 'no allow-listed scheme survives');
        self::assertStringStartsWith('{', $escaper->jsonLd(['x' => $hostile]));
    }
}
