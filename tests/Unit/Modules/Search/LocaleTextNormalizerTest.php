<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Search\LocaleTextNormalizer;
use QuestionAnswer\Modules\Search\SearchRejected;

#[CoversClass(LocaleTextNormalizer::class)]
final class LocaleTextNormalizerTest extends TestCase
{
    private LocaleTextNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new LocaleTextNormalizer();
    }

    public function testCanonicalLocaleNormalizesSubtagCasing(): void
    {
        self::assertSame('en', LocaleTextNormalizer::canonicalLocale('EN'));
        self::assertSame('pt-BR', LocaleTextNormalizer::canonicalLocale('pt-br'));
        self::assertSame('sr-Latn-RS', LocaleTextNormalizer::canonicalLocale('SR-LATN-rs'));
        self::assertSame('de-AT', LocaleTextNormalizer::canonicalLocale('de-at'));
        self::assertSame('pt', LocaleTextNormalizer::primaryLanguage('pt-BR'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLocales(): iterable
    {
        yield 'empty' => [''];
        yield 'path traversal' => ['../en'];
        yield 'underscore instead of hyphen' => ['en_US'];
        yield 'crlf injection' => ["en\r\nX-Injected: 1"];
        yield 'sql injection attempt' => ["en' OR 1=1--"];
        yield 'bidi control in locale' => ["en\u{202E}"];
        yield 'exceeds 35 chars' => ['en-latn-us-abcdefgh-12345678-12345678'];
        yield 'single letter' => ['e'];
    }

    #[DataProvider('invalidLocales')]
    public function testRejectsInvalidLocaleTagsFailClosed(string $badLocale): void
    {
        $this->expectException(SearchRejected::class);

        LocaleTextNormalizer::canonicalLocale($badLocale);
    }

    public function testGermanNormalizationFoldsUmlautsAndEszett(): void
    {
        self::assertSame(
            'ueberpruefung der strasse und oel gross',
            $this->normalizer->normalize('Überprüfung der Straße und Öl GROẞ', 'de')
        );
        self::assertSame(
            'ueberpruefung der strasse',
            $this->normalizer->normalize('Ueberpruefung der Strasse', 'de-AT')
        );
    }

    public function testTurkishNormalizationHandlesDottedAndDotlessI(): void
    {
        self::assertSame(
            'istanbul igdir sehir',
            $this->normalizer->normalize('İSTANBUL Iğdır Şehir', 'tr')
        );
    }

    public function testLatinDiacriticsAndLigaturesFoldDeterministically(): void
    {
        self::assertSame(
            'resume naive coeur',
            $this->normalizer->normalize('Résumé naïve cœur', 'fr')
        );
        self::assertSame(
            'acao configuracao',
            $this->normalizer->normalize('Ação configuração', 'pt-BR')
        );
        self::assertSame(
            'lodz oresund',
            $this->normalizer->normalize('Łódź Øresund', 'pl')
        );
    }

    public function testArabicNormalizationStripsTashkeelTatweelAndNormalizesAlefAndDigits(): void
    {
        self::assertSame(
            'الاسلام 2026 مدرسه علي',
            $this->normalizer->normalize('الإِسْلَامُ ٢٠٢٦ مَدْرَسَـــة عَلَى', 'ar')
        );
    }

    public function testGreekNormalizationFoldsFinalSigmaAndTonos(): void
    {
        self::assertSame(
            'λογοσ και ελλαδα',
            $this->normalizer->normalize('Λόγος και Ελλάδα', 'el')
        );
    }

    public function testJapaneseNormalizationFoldsFullWidthAscii(): void
    {
        self::assertSame(
            'php 8.5 ガイド',
            $this->normalizer->normalize('ＰＨＰ　８．５ ガイド', 'ja')
        );
    }

    public function testStripsBidiSpoofingAndControlCharacters(): void
    {
        $poisoned = "cache\u{202E}txt.exe\u{2066}\x00\x07\tguide\u{200F}";

        self::assertSame(
            'cachetxt.exe guide',
            $this->normalizer->normalize($poisoned, 'en')
        );
    }

    public function testTokenizeIsDeterministicDeduplicatedAndScriptAware(): void
    {
        self::assertSame(
            ['ueberpruefung', 'der', 'strasse'],
            $this->normalizer->tokenize('Überprüfung der Straße überprüfung', 'de')
        );

        // Short 2-char tokens are preserved for Arabic/Japanese/Greek scripts.
        self::assertSame(
            ['في', 'البحث'],
            $this->normalizer->tokenize('في البحث', 'ar')
        );
    }
}
