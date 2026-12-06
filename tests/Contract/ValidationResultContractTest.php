<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Contract\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Validation\ValidationResult;

/**
 * Contract test for the ValidationResult value object.
 *
 * Every implementation of the Validator contract returns this type, so these assertions
 * are the promise those implementations make: a valid result carries clean data and no
 * errors, an invalid result carries errors and is not valid, and neither can be mutated.
 */
#[CoversClass(ValidationResult::class)]
final class ValidationResultContractTest extends TestCase
{
    public function testValidResultCarriesCleanDataAndNoErrors(): void
    {
        $result = new ValidationResult(['title' => 'How do I start?']);

        self::assertSame(['title' => 'How do I start?'], $result->validated);
        self::assertSame([], $result->errors);
        self::assertTrue($result->isValid());
    }

    public function testInvalidResultIsNotValidAndKeepsFieldErrors(): void
    {
        $result = new ValidationResult([], ['title' => ['validation.required']]);

        self::assertSame(['title' => ['validation.required']], $result->errors);
        self::assertFalse($result->isValid());
    }

    public function testAFieldCanCarrySeveralMessages(): void
    {
        $errors = ['title' => ['validation.required', 'validation.max_length']];

        $result = new ValidationResult([], $errors);

        self::assertSame($errors, $result->errors);
        self::assertFalse($result->isValid());
    }

    public function testErrorsMakeTheResultInvalidEvenWhenDataIsPresent(): void
    {
        $result = new ValidationResult(['title' => 'Kept value'], ['body' => ['validation.required']]);

        self::assertSame(['title' => 'Kept value'], $result->validated);
        self::assertFalse($result->isValid());
    }

    public function testTheValueObjectIsImmutable(): void
    {
        $result = new ValidationResult(['title' => 'value']);
        $property = new \ReflectionProperty(ValidationResult::class, 'validated');

        self::assertTrue($property->isReadOnly());
    }
}
