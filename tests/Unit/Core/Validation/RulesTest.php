<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Validation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Validation\Rules\Email;
use QuestionAnswer\Core\Validation\Rules\EnumRule;
use QuestionAnswer\Core\Validation\Rules\IntegerRange;
use QuestionAnswer\Core\Validation\Rules\Locale;
use QuestionAnswer\Core\Validation\Rules\Required;
use QuestionAnswer\Core\Validation\Rules\StringLength;
use QuestionAnswer\Core\Validation\Rules\Url;
use QuestionAnswer\Core\Validation\ValidationMessages;

final class RulesTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function requiredCases(): iterable
    {
        yield 'present' => ['text', null];
        yield 'empty string' => ['', ValidationMessages::REQUIRED];
        yield 'whitespace only' => ["  \t\n", ValidationMessages::REQUIRED];
        yield 'null' => [null, ValidationMessages::REQUIRED];
        yield 'zero is present' => [0, null];
    }

    #[DataProvider('requiredCases')]
    public function testRequired(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new Required())->validate('title', $value));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function stringLengthCases(): iterable
    {
        yield 'inside the range' => ['hello', null];
        yield 'at the minimum' => ['ab', null];
        yield 'at the maximum' => ['abcde', null];
        yield 'too short' => ['a', ValidationMessages::STRING_LENGTH];
        yield 'too long' => ['abcdef', ValidationMessages::STRING_LENGTH];
        yield 'multibyte is counted in characters' => ['ää', null];
    }

    #[DataProvider('stringLengthCases')]
    public function testStringLength(string $value, ?string $expected): void
    {
        self::assertSame($expected, (new StringLength(2, 5))->validate('title', $value));
    }

    public function testStringLengthRejectsANonString(): void
    {
        self::assertSame(ValidationMessages::STRING_LENGTH, (new StringLength())->validate('title', 42));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function integerRangeCases(): iterable
    {
        yield 'int inside' => [5, null];
        yield 'digits inside' => ['5', null];
        yield 'at the minimum' => [1, null];
        yield 'at the maximum' => ['10', null];
        yield 'below the minimum' => [0, ValidationMessages::INTEGER_RANGE];
        yield 'above the maximum' => ['11', ValidationMessages::INTEGER_RANGE];
        yield 'negative' => ['-3', ValidationMessages::INTEGER_RANGE];
        yield 'float string' => ['1.5', ValidationMessages::NOT_AN_INTEGER];
        yield 'exponent' => ['1e3', ValidationMessages::NOT_AN_INTEGER];
        yield 'trailing text' => ['12abc', ValidationMessages::NOT_AN_INTEGER];
        yield 'leading space' => [' 12', ValidationMessages::NOT_AN_INTEGER];
        yield 'hex' => ['0x10', ValidationMessages::NOT_AN_INTEGER];
        yield 'bool' => [true, ValidationMessages::NOT_AN_INTEGER];
        yield 'array' => [[1], ValidationMessages::NOT_AN_INTEGER];
    }

    #[DataProvider('integerRangeCases')]
    public function testIntegerRange(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new IntegerRange(1, 10))->validate('count', $value));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function enumCases(): iterable
    {
        yield 'allowed' => ['draft', null];
        yield 'another allowed value' => ['published', null];
        yield 'not allowed' => ['deleted', ValidationMessages::ENUM];
        yield 'wrong case' => ['Draft', ValidationMessages::ENUM];
        yield 'empty' => ['', ValidationMessages::ENUM];
        yield 'null is absent, not invalid' => [null, null];
        yield 'int is not a string member' => [1, ValidationMessages::ENUM];
    }

    #[DataProvider('enumCases')]
    public function testEnumRule(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new EnumRule(['draft', 'published']))->validate('status', $value));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function emailCases(): iterable
    {
        yield 'plain' => ['user@example.com', null];
        yield 'subdomain and plus' => ['user+tag@mail.example.co.uk', null];
        yield 'missing at' => ['userexample.com', ValidationMessages::EMAIL];
        yield 'missing domain dot' => ['user@localhost', ValidationMessages::EMAIL];
        yield 'empty' => ['', ValidationMessages::EMAIL];
        yield 'too long' => [str_repeat('a', 250) . '@example.com', ValidationMessages::EMAIL];
        yield 'not a string' => [123, ValidationMessages::EMAIL];
    }

    #[DataProvider('emailCases')]
    public function testEmail(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new Email())->validate('email', $value));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function urlCases(): iterable
    {
        yield 'https' => ['https://example.com/questions/42', null];
        yield 'http' => ['http://example.com/', null];
        yield 'javascript scheme' => ['javascript:alert(1)', ValidationMessages::URL];
        yield 'data scheme' => ['data:text/html;base64,PHNjcmlwdD4=', ValidationMessages::URL];
        yield 'file scheme' => ['file:///etc/passwd', ValidationMessages::URL];
        yield 'protocol relative' => ['//evil.example/x', ValidationMessages::URL];
        yield 'no host' => ['https://', ValidationMessages::URL];
        yield 'relative path' => ['/questions/42', ValidationMessages::URL];
        yield 'not a string' => [false, ValidationMessages::URL];
        yield 'null is absent, not invalid' => [null, null];
    }

    #[DataProvider('urlCases')]
    public function testUrl(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new Url())->validate('link', $value));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function localeCases(): iterable
    {
        yield 'language' => ['en', null];
        yield 'language and region' => ['de-DE', null];
        yield 'language, script and region' => ['zh-Hant-TW', null];
        yield 'numeric region' => ['es-419', null];
        yield 'uppercase language' => ['EN', ValidationMessages::LOCALE];
        yield 'bad region' => ['en-usa', ValidationMessages::LOCALE];
        yield 'too many parts' => ['en-US-x-private', ValidationMessages::LOCALE];
        yield 'empty' => ['', ValidationMessages::LOCALE];
        yield 'not a string' => [['en'], ValidationMessages::LOCALE];
    }

    #[DataProvider('localeCases')]
    public function testLocale(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new Locale())->validate('locale', $value));
    }

    public function testNoRuleEverThrowsOnHostileInput(): void
    {
        $hostile = ["\x00", "\xB1\x31", str_repeat('<', 5000), null, [], 3.5];
        $results = [];

        foreach ($hostile as $value) {
            $results[] = (new Required())->validate('f', $value);
            $results[] = (new StringLength())->validate('f', $value);
            $results[] = (new IntegerRange())->validate('f', $value);
            $results[] = (new EnumRule(['a']))->validate('f', $value);
            $results[] = (new Email())->validate('f', $value);
            $results[] = (new Url())->validate('f', $value);
            $results[] = (new Locale())->validate('f', $value);
        }

        self::assertCount(count($hostile) * 7, $results, 'every rule answered every hostile input');

        foreach ($results as $result) {
            if ($result !== null) {
                self::assertStringStartsWith('validation.', $result, 'a failure is a message ID, not text');
            }
        }
    }
}
