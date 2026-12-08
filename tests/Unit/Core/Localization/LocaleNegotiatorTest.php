<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Localization;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Localization\LocaleNegotiator;

#[CoversClass(LocaleNegotiator::class)]
final class LocaleNegotiatorTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const AVAILABLE = ['en', 'de-DE', 'pt', 'pt-BR', 'zh-Hant-TW'];

    private function negotiator(int $maxRanges = 20, int $maxHeaderLength = 1024): LocaleNegotiator
    {
        return new LocaleNegotiator($maxRanges, $maxHeaderLength);
    }

    public function testAnExplicitLocaleWinsOverHeaderAndDefault(): void
    {
        self::assertSame('de-DE', $this->negotiator()->resolve('de-DE', 'pt-BR,pt;q=0.9', self::AVAILABLE, 'en'));
    }

    public function testTheUserPreferenceWinsOverTheHeader(): void
    {
        self::assertSame('pt-BR', $this->negotiator()->resolve('pt-BR', 'en-US,en;q=0.9', self::AVAILABLE, 'en'));
    }

    public function testAnUnknownExplicitLocaleFallsThroughToTheHeader(): void
    {
        self::assertSame('pt', $this->negotiator()->resolve('fr-FR', 'pt;q=0.8', self::AVAILABLE, 'en'));
    }

    public function testAnUnknownExplicitLocaleWithNoHeaderFallsBackToTheDefault(): void
    {
        self::assertSame('en', $this->negotiator()->resolve('fr-FR', null, self::AVAILABLE, 'en'));
    }

    public function testTheHighestQualityRangeWins(): void
    {
        self::assertSame('pt-BR', $this->negotiator()->resolve(null, 'en;q=0.4, pt-BR;q=0.9', self::AVAILABLE, 'en'));
    }

    public function testEqualQualityKeepsTheHeaderOrder(): void
    {
        // The header order is the tie-break: whichever appears first wins at equal quality.
        self::assertSame('de-DE', $this->negotiator()->resolve(null, 'de-DE;q=0.5, pt;q=0.5', self::AVAILABLE, 'en'));
        self::assertSame('pt', $this->negotiator()->resolve(null, 'pt;q=0.5, de-DE;q=0.5', self::AVAILABLE, 'en'));
    }

    public function testARegionTagFallsBackToItsLanguage(): void
    {
        self::assertSame('pt', $this->negotiator()->resolve(null, 'pt-PT', self::AVAILABLE, 'en'));
    }

    public function testAWildcardStatesNoPreference(): void
    {
        self::assertSame('en', $this->negotiator()->resolve(null, '*', self::AVAILABLE, 'en'));
        self::assertSame(
            'de-DE',
            $this->negotiator()->resolve(null, '*, de-DE', self::AVAILABLE, 'en'),
            'the wildcard is ignored and the concrete range beside it still applies'
        );
    }

    public function testAZeroQualityRangeIsIgnored(): void
    {
        self::assertSame('en', $this->negotiator()->resolve(null, 'pt;q=0', self::AVAILABLE, 'en'));
        self::assertSame(
            'de-DE',
            $this->negotiator()->resolve(null, 'pt;q=0, de-DE;q=0.2', self::AVAILABLE, 'en'),
            'a rejected range must not shadow a later acceptable one'
        );
    }

    public function testMalformedRangesAreSkippedAndValidSiblingsStillUsed(): void
    {
        $header = 'not a tag, de-DE, , en;q=bogus, pt;q=0.1';

        self::assertSame('de-DE', $this->negotiator()->resolve(null, $header, self::AVAILABLE, 'en'));
    }

    public function testAnOversizedHeaderIsRejectedWholesale(): void
    {
        $header = 'de-DE,' . str_repeat('en,', 400);

        self::assertSame('en', $this->negotiator()->resolve(null, $header, self::AVAILABLE, 'en'));
    }

    public function testACrlfHeaderIsRejectedWholesale(): void
    {
        self::assertSame(
            'en',
            $this->negotiator()->resolve(null, "de-DE\r\nX-Injected: 1", self::AVAILABLE, 'en'),
            'a header carrying control characters is not partially trusted'
        );
    }

    public function testTheHeaderLengthBoundIsConfigurable(): void
    {
        self::assertSame(
            'en',
            $this->negotiator(maxHeaderLength: 5)->resolve(null, 'de-DE,pt', self::AVAILABLE, 'en'),
            'a header over the bound is dropped whole'
        );
        self::assertSame('de-DE', $this->negotiator(maxHeaderLength: 50)->resolve(null, 'de-DE,pt', self::AVAILABLE, 'en'));
    }

    public function testMatchingIsCaseInsensitiveAndReturnsTheConfiguredSpelling(): void
    {
        self::assertSame('de-DE', $this->negotiator()->resolve('DE-de', null, self::AVAILABLE, 'en'));
        self::assertSame('pt-BR', $this->negotiator()->resolve(null, 'PT-br', self::AVAILABLE, 'en'));
    }

    public function testAnEmptyAvailableListIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->negotiator()->resolve(null, null, [], 'en');
    }

    public function testADefaultOutsideTheAllowListIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->negotiator()->resolve(null, null, ['en'], 'de-DE');
    }

    public function testTheFallbackChainIsExactThenLanguageThenDefault(): void
    {
        self::assertSame(
            ['pt-BR', 'pt', 'en'],
            $this->negotiator()->fallbackChain('pt-BR', self::AVAILABLE, 'en')
        );
    }

    public function testTheFallbackChainDeduplicates(): void
    {
        self::assertSame(['pt', 'en'], $this->negotiator()->fallbackChain('pt', self::AVAILABLE, 'en'));
        self::assertSame(['en'], $this->negotiator()->fallbackChain('en', self::AVAILABLE, 'en'));
    }

    public function testTheFallbackChainForAnUnknownLocaleIsJustTheDefault(): void
    {
        self::assertSame(['en'], $this->negotiator()->fallbackChain('fr-FR', self::AVAILABLE, 'en'));
    }

    public function testResolutionIsDeterministic(): void
    {
        $negotiator = $this->negotiator();
        $first = $negotiator->resolve(null, 'pt-BR;q=0.8, de-DE;q=0.8', self::AVAILABLE, 'en');

        for ($i = 0; $i < 5; $i++) {
            self::assertSame($first, $negotiator->resolve(null, 'pt-BR;q=0.8, de-DE;q=0.8', self::AVAILABLE, 'en'));
        }
    }

    public function testTheRangeBoundIsEnforcedSoALateRangeCannotWin(): void
    {
        // 25 ranges, only the last one is available; the bound must drop it.
        $ranges = array_fill(0, 24, 'xx');
        $ranges[] = 'de-DE';
        $header = implode(', ', $ranges);

        self::assertSame('en', $this->negotiator(maxRanges: 20)->resolve(null, $header, self::AVAILABLE, 'en'));
        self::assertSame('de-DE', $this->negotiator(maxRanges: 30)->resolve(null, $header, self::AVAILABLE, 'en'));
    }

    public function testTheConfiguredRangeLimitIsTwenty(): void
    {
        $config = require dirname(__DIR__, 4) . '/config/localization.php';

        self::assertIsArray($config);
        self::assertSame(20, $config['max_accept_language_ranges'] ?? null, 'the negotiator default must match config/localization.php');
    }
}
