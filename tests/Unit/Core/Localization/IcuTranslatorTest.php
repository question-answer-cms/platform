<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Localization;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Localization\LocaleResolver;
use QuestionAnswer\Core\Localization\CompiledCatalogueLoader;
use QuestionAnswer\Core\Localization\IcuMessageFormatter;
use QuestionAnswer\Core\Localization\IcuTranslator;

#[CoversClass(IcuTranslator::class)]
final class IcuTranslatorTest extends TestCase
{
    /**
     * A minimal resolver implementing the same bounded chain the real one provides, so this test
     * does not depend on the negotiator's own task.
     */
    private function resolver(): LocaleResolver
    {
        return new class implements LocaleResolver {
            public function resolve(?string $explicitLocale, ?string $acceptLanguage, array $available, string $default): string
            {
                return $explicitLocale !== null && in_array($explicitLocale, $available, true)
                    ? $explicitLocale
                    : $default;
            }

            public function fallbackChain(string $locale, array $available, string $default): array
            {
                $chain = [];

                if (in_array($locale, $available, true)) {
                    $chain[] = $locale;
                }

                $language = explode('-', $locale)[0];

                if ($language !== $locale && in_array($language, $available, true) && !in_array($language, $chain, true)) {
                    $chain[] = $language;
                }

                if (!in_array($default, $chain, true)) {
                    $chain[] = $default;
                }

                return $chain;
            }
        };
    }

    /**
     * @param array<string, array<string, array<string, string>>> $catalogues
     * @param list<string>                                        $available
     */
    private function translator(array $catalogues, array $available = ['en', 'de'], string $default = 'en'): IcuTranslator
    {
        return new IcuTranslator(
            new CompiledCatalogueLoader($catalogues),
            new IcuMessageFormatter(preferIntl: false),
            $this->resolver(),
            $available,
            $default,
        );
    }

    /**
     * @return array<string, array<string, array<string, string>>>
     */
    private function catalogues(): array
    {
        return [
            'en' => [
                'default' => [
                    'greeting' => 'Hello {name}',
                    'answers' => '{count, plural, =0 {No answers yet} one {# answer} other {# answers}}',
                ],
            ],
            'de' => [
                'default' => [
                    'greeting' => 'Hallo {name}',
                    'answers' => '{count, plural, one {# Antwort} other {# Antworten}}',
                ],
            ],
        ];
    }

    public function testTranslatesForTheRequestedLocale(): void
    {
        $translator = $this->translator($this->catalogues());

        self::assertSame('Hello Ada', $translator->translate('greeting', ['name' => 'Ada'], 'en'));
        self::assertSame('Hallo Ada', $translator->translate('greeting', ['name' => 'Ada'], 'de'));
    }

    public function testFallsBackToTheDefaultLocaleForAMissingKey(): void
    {
        $catalogues = $this->catalogues();
        unset($catalogues['de']['default']['greeting']);

        $translator = $this->translator($catalogues);

        self::assertSame('Hello Ada', $translator->translate('greeting', ['name' => 'Ada'], 'de'));
        self::assertTrue($translator->has('greeting', 'de'), 'a fallback means the message is available');
    }

    public function testPluralRenderingGoesThroughTheTranslator(): void
    {
        $translator = $this->translator($this->catalogues());

        self::assertSame('No answers yet', $translator->translate('answers', ['count' => 0], 'en'));
        self::assertSame('1 answer', $translator->translate('answers', ['count' => 1], 'en'));
        self::assertSame('3 answers', $translator->translate('answers', ['count' => 3], 'en'));
        self::assertSame('3 Antworten', $translator->translate('answers', ['count' => 3], 'de'));
    }

    public function testAnUnknownMessageIsAnErrorRatherThanTheID(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->translator($this->catalogues())->translate('nope', [], 'en');
    }

    public function testHasReportsAbsence(): void
    {
        self::assertTrue($this->translator($this->catalogues())->has('greeting', 'en'));
        self::assertFalse($this->translator($this->catalogues())->has('missing.key', 'en'));
    }

    public function testWithLocaleBindsSubsequentTranslations(): void
    {
        $translator = $this->translator($this->catalogues())->withLocale('de');

        self::assertSame('Hallo Ada', $translator->translate('greeting', ['name' => 'Ada']));
    }

    public function testALocaleWithoutTheDomainContributesNothingRatherThanFailing(): void
    {
        $catalogues = $this->catalogues();
        unset($catalogues['de']);

        $translator = $this->translator($catalogues);

        self::assertSame('Hello Ada', $translator->translate('greeting', ['name' => 'Ada'], 'de'));
    }

    public function testAMissingParameterIsReportedByTheFormatter(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->translator($this->catalogues())->translate('greeting', [], 'en');
    }
}
