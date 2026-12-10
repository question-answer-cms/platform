<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Localization;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Localization\IcuMessageFormatter;

/**
 * The deterministic fallback used when `intl` is absent, which is the hosting default.
 */
#[CoversClass(IcuMessageFormatter::class)]
final class IcuMessageFormatterTest extends TestCase
{
    private function formatter(): IcuMessageFormatter
    {
        // intl is optional; the fallback is what a host without it runs, so it is tested directly.
        return new IcuMessageFormatter(preferIntl: false);
    }

    public function testASimplePlaceholderIsSubstituted(): void
    {
        self::assertSame('Hello Ada', $this->formatter()->format('Hello {name}', ['name' => 'Ada'], 'en'));
    }

    public function testSeveralPlaceholdersAreSubstituted(): void
    {
        self::assertSame(
            'Ada has 3 answers',
            $this->formatter()->format('{who} has {count} answers', ['who' => 'Ada', 'count' => 3], 'en')
        );
    }

    public function testAPluralRendersTheOneBranch(): void
    {
        self::assertSame(
            '1 answer',
            $this->formatter()->format('{count, plural, one {# answer} other {# answers}}', ['count' => 1], 'en')
        );
    }

    public function testAPluralRendersTheOtherBranch(): void
    {
        self::assertSame(
            '4 answers',
            $this->formatter()->format('{count, plural, one {# answer} other {# answers}}', ['count' => 4], 'en')
        );
    }

    public function testAnExactPluralCaseWins(): void
    {
        self::assertSame(
            'No answers yet',
            $this->formatter()->format(
                '{count, plural, =0 {No answers yet} one {# answer} other {# answers}}',
                ['count' => 0],
                'en'
            )
        );
    }

    public function testAZeroKeywordIsUsedWhenThereIsNoExactCase(): void
    {
        self::assertSame(
            'zero',
            $this->formatter()->format('{count, plural, zero {zero} other {other}}', ['count' => 0], 'en')
        );
    }

    public function testASelectRendersTheMatchingBranch(): void
    {
        $pattern = '{level, select, public {Public} private {Private} other {Unlisted}}';
        $formatter = $this->formatter();

        self::assertSame('Public', $formatter->format($pattern, ['level' => 'public'], 'en'));
        self::assertSame('Private', $formatter->format($pattern, ['level' => 'private'], 'en'));
        self::assertSame('Unlisted', $formatter->format($pattern, ['level' => 'secret'], 'en'));
    }

    public function testNestedPlaceholdersInsideABranchAreRendered(): void
    {
        self::assertSame(
            '4 answers by Ada',
            $this->formatter()->format(
                '{count, plural, one {# answer by {name}} other {# answers by {name}}}',
                ['count' => 4, 'name' => 'Ada'],
                'en'
            )
        );
    }

    public function testGermanPluralsUseTheSameKeywordsInTheFallback(): void
    {
        self::assertSame(
            '3 Antworten',
            $this->formatter()->format('{count, plural, one {# Antwort} other {# Antworten}}', ['count' => 3], 'de')
        );
    }

    public function testAMissingParameterIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->formatter()->format('Hello {name}', [], 'en');
    }

    public function testUnbalancedBracesAreAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->formatter()->format('Hello {name', ['name' => 'Ada'], 'en');
    }

    public function testAnUnsupportedFormatTypeFailsRatherThanLeakingPatternSyntax(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->formatter()->format('{when, date, short}', ['when' => 'today'], 'en');
    }

    public function testAPluralWithoutAnOtherBranchIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->formatter()->format('{count, plural, one {# answer}}', ['count' => 7], 'en');
    }

    public function testTextOutsidePlaceholdersIsUntouched(): void
    {
        self::assertSame(
            'Literal <b>text</b> {not a placeholder}',
            $this->formatter()->format("Literal <b>text</b> '{not a placeholder}'", [], 'en'),
            'ICU quoting makes a literal brace possible without it being a parameter'
        );
    }
}
