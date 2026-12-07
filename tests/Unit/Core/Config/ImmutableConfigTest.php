<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Config;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Config\ImmutableConfig;

#[CoversClass(ImmutableConfig::class)]
final class ImmutableConfigTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        return [
            'app' => [
                'name' => 'QuestionAnswer',
                'debug' => false,
                'workers' => 4,
                'nested' => ['deep' => 'value'],
                'nullable' => null,
            ],
            'empty' => '',
        ];
    }

    private function config(): ImmutableConfig
    {
        return new ImmutableConfig($this->values());
    }

    public function testReadsNestedValuesByDottedKey(): void
    {
        self::assertSame('QuestionAnswer', $this->config()->string('app.name'));
        self::assertSame('value', $this->config()->string('app.nested.deep'));
    }

    public function testHasDistinguishesAMissingKeyFromANullValue(): void
    {
        $config = $this->config();

        self::assertTrue($config->has('app.nullable'));
        self::assertNull($config->get('app.nullable'));
        self::assertFalse($config->has('app.absent'));
        self::assertFalse($config->has('app.nullable.deeper'));
    }

    public function testGetReturnsTheDefaultForAMissingKey(): void
    {
        self::assertSame('fallback', $this->config()->get('app.absent', 'fallback'));
        self::assertNull($this->config()->get('app.absent'));
    }

    public function testGetReturnsAnEmptyStringRatherThanTheDefault(): void
    {
        self::assertSame('', $this->config()->get('empty', 'fallback'));
    }

    public function testTypedGettersReturnTheirTypes(): void
    {
        $config = $this->config();

        self::assertFalse($config->bool('app.debug'));
        self::assertSame(4, $config->int('app.workers'));
        self::assertSame('QuestionAnswer', $config->string('app.name'));
    }

    public function testAMissingKeyThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Configuration key "app.absent" is missing.');

        $this->config()->string('app.absent');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mistypedKeys(): iterable
    {
        yield 'string getter on an integer' => ['app.workers', 'string'];
        yield 'string getter on a boolean' => ['app.debug', 'string'];
        yield 'int getter on a numeric string' => ['app.name', 'int'];
        yield 'int getter on a boolean' => ['app.debug', 'int'];
        yield 'bool getter on an integer one' => ['app.workers', 'bool'];
        yield 'bool getter on a string' => ['app.name', 'bool'];
        yield 'string getter on an array' => ['app.nested', 'string'];
        yield 'string getter on null' => ['app.nullable', 'string'];
    }

    /**
     * A coercion here is how a production flag gets enabled by the string "false".
     */
    #[DataProvider('mistypedKeys')]
    public function testAMistypedValueThrows(string $key, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->callTyped($this->config(), $type, $key);
    }

    private function callTyped(ImmutableConfig $config, string $type, string $key): mixed
    {
        return match ($type) {
            'string' => $config->string($key),
            'int' => $config->int($key),
            'bool' => $config->bool($key),
            default => throw new LogicException('Unsupported type in the data provider: ' . $type),
        };
    }

    public function testTheMessageNamesTheKeyAndTypeButNeverTheValue(): void
    {
        $config = new ImmutableConfig(['smtp' => ['password' => 12345]]);

        try {
            $config->string('smtp.password');
            self::fail('a mistyped secret must throw');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('smtp.password', $exception->getMessage());
            self::assertStringContainsString('must be a string', $exception->getMessage());
            self::assertStringContainsString('int', $exception->getMessage(), 'the actual type is named');
            self::assertStringNotContainsString('12345', $exception->getMessage(), 'a secret must not reach the message');
        }
    }

    public function testTheConfigurationCannotBeChangedAfterConstruction(): void
    {
        $source = ['app' => ['name' => 'QuestionAnswer']];
        $config = new ImmutableConfig($source);

        $source['app']['name'] = 'Tampered';

        self::assertSame('QuestionAnswer', $config->string('app.name'), 'the constructor keeps its own copy');
    }
}
