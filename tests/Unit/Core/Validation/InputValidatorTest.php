<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Validation\InputValidator;
use QuestionAnswer\Core\Validation\Rules\IntegerRange;
use QuestionAnswer\Core\Validation\Rules\Required;
use QuestionAnswer\Core\Validation\Rules\StringLength;
use QuestionAnswer\Core\Validation\Utf8Normalizer;
use QuestionAnswer\Core\Validation\ValidationMessages;
use QuestionAnswer\Contracts\Validation\ValidationResult;

#[CoversClass(InputValidator::class)]
#[CoversClass(Utf8Normalizer::class)]
final class InputValidatorTest extends TestCase
{
    private function validator(): InputValidator
    {
        return new InputValidator();
    }

    public function testPassingInputYieldsValidatedDataAndNoErrors(): void
    {
        $result = $this->validator()->validate(
            ['title' => 'A question', 'count' => '3'],
            [
                'title' => [new Required(), new StringLength(1, 20)],
                'count' => [new IntegerRange(1, 10)],
            ]
        );

        self::assertTrue($result->isValid());
        self::assertSame(['title' => 'A question', 'count' => '3'], $result->validated);
        self::assertSame([], $result->errors);
    }

    public function testAFailingFieldReportsAMessageIdRatherThanText(): void
    {
        $result = $this->validator()->validate(
            ['title' => ''],
            ['title' => [new Required()]]
        );

        self::assertFalse($result->isValid());
        self::assertSame([ValidationMessages::REQUIRED], $result->errors['title']);
        self::assertStringStartsWith('validation.', $result->errors['title'][0]);
    }

    public function testOnlyTheFirstFailingRuleForAFieldIsReported(): void
    {
        $result = $this->validator()->validate(
            ['title' => 'x'],
            ['title' => [new StringLength(5, 10), new Required()]]
        );

        self::assertSame([ValidationMessages::STRING_LENGTH], $result->errors['title']);
    }

    public function testFieldsNotDeclaredInTheSchemaAreDropped(): void
    {
        $result = $this->validator()->validate(
            ['title' => 'ok', 'is_admin' => '1'],
            ['title' => [new Required()]]
        );

        self::assertArrayNotHasKey('is_admin', $result->validated, 'undeclared input must not be copied');
    }

    public function testAMissingOptionalFieldIsNotReportedAndNotCopied(): void
    {
        $result = $this->validator()->validate([], ['subtitle' => [new StringLength(0, 20)]]);

        self::assertArrayNotHasKey('subtitle', $result->validated);
        self::assertArrayNotHasKey('subtitle', $result->errors);
    }

    public function testBidiControlCharactersAreStrippedBeforeValidation(): void
    {
        $result = $this->validator()->validate(
            ['title' => "safe\u{202E}txet\u{2066}"],
            ['title' => [new Required()]]
        );

        self::assertSame('safetxet', $result->validated['title']);
    }

    public function testInvalidUtf8IsReportedRatherThanPassedOn(): void
    {
        $result = $this->validator()->validate(
            ['title' => "\xB1\x31"],
            ['title' => [new Required()]]
        );

        self::assertFalse($result->isValid());
        self::assertSame([ValidationMessages::INVALID_UTF8], $result->errors['title']);
        self::assertArrayNotHasKey('title', $result->validated);
    }

    public function testTwoFieldsCanFailIndependently(): void
    {
        $result = $this->validator()->validate(
            ['title' => '', 'count' => '99'],
            [
                'title' => [new Required()],
                'count' => [new IntegerRange(1, 10)],
            ]
        );

        self::assertSame(
            [
                'title' => [ValidationMessages::REQUIRED],
                'count' => [ValidationMessages::INTEGER_RANGE],
            ],
            $result->errors
        );
    }

    public function testAResultWithNoErrorsIsValid(): void
    {
        self::assertTrue((new ValidationResult([]))->isValid());
        self::assertFalse((new ValidationResult([], ['a' => ['x']]))->isValid());
    }

    public function testThePassesHelperChecksASingleRule(): void
    {
        $validator = $this->validator();

        self::assertTrue($validator->passes(['n' => '5'], 'n', new IntegerRange(1, 10)));
        self::assertFalse($validator->passes(['n' => '50'], 'n', new IntegerRange(1, 10)));
    }
}
