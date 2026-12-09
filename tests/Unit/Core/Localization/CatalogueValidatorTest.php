<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Localization;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Localization\CatalogueBuildFailed;
use QuestionAnswer\Core\Localization\CatalogueValidator;
use QuestionAnswer\Core\Localization\PhpCatalogueLoader;

#[CoversClass(CatalogueValidator::class)]
#[CoversClass(CatalogueBuildFailed::class)]
final class CatalogueValidatorTest extends TestCase
{
    public function testACatalogueMirroringTheDefaultPasses(): void
    {
        self::expectNotToPerformAssertions();

        (new CatalogueValidator())->assertComplete('de', ['a' => 'A', 'b' => 'B'], ['a' => 'A-de', 'b' => 'B-de']);
    }

    public function testALocaleMissingAKeyFailsTheBuild(): void
    {
        $this->expectException(CatalogueBuildFailed::class);
        $this->expectExceptionMessage('missing 1 key');

        (new CatalogueValidator())->assertComplete('de', ['a' => 'A', 'b' => 'B'], ['a' => 'A-de']);
    }

    public function testAKeyTheDefaultDoesNotDefineFailsTheBuild(): void
    {
        $this->expectException(CatalogueBuildFailed::class);
        $this->expectExceptionMessage('the fallback would be missing it');

        (new CatalogueValidator())->assertComplete('de', ['a' => 'A'], ['a' => 'A-de', 'extra' => 'Extra']);
    }

    public function testAnEmptyDefaultCatalogueFailsTheBuild(): void
    {
        $this->expectException(CatalogueBuildFailed::class);

        (new CatalogueValidator())->assertComplete('de', [], ['a' => 'A']);
    }

    public function testTheAggregateCheckRequiresTheDefaultLocaleToExist(): void
    {
        $this->expectException(CatalogueBuildFailed::class);
        $this->expectExceptionMessage('no catalogue');

        (new CatalogueValidator())->assertAll('en', ['de' => ['a' => 'A']]);
    }

    public function testTheAggregateCheckWalksEveryLocale(): void
    {
        $this->expectException(CatalogueBuildFailed::class);

        (new CatalogueValidator())->assertAll('en', [
            'en' => ['a' => 'A', 'b' => 'B'],
            'de' => ['a' => 'A-de', 'b' => 'B-de'],
            'fr' => ['a' => 'A-fr'],
        ]);
    }

    public function testTheShippedCataloguesLoadAndAreComplete(): void
    {
        $path = dirname(__DIR__, 4) . '/resources/lang';

        /** @var array<string, list<string>> $manifest */
        $manifest = require $path . '/manifest.php';
        $loader = new PhpCatalogueLoader($path, $manifest);

        $validator = new CatalogueValidator();

        foreach ($manifest['en'] as $domain) {
            $catalogue = $loader->load('en', $domain);

            self::assertNotSame([], $catalogue, $domain . ' must not be empty');

            // The English catalogue is the fallback for every other locale, so each of its
            // domains must be complete against itself before any translation is added.
            $validator->assertComplete('en', $catalogue, $catalogue);
        }
    }
}
