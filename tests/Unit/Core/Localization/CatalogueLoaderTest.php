<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Localization;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Localization\CompiledCatalogueLoader;
use QuestionAnswer\Core\Localization\PhpCatalogueLoader;

#[CoversClass(CompiledCatalogueLoader::class)]
#[CoversClass(PhpCatalogueLoader::class)]
final class CatalogueLoaderTest extends TestCase
{
    private function languagePath(): string
    {
        return dirname(__DIR__, 4) . '/resources/lang';
    }

    /**
     * @return array<string, list<string>>
     */
    private function manifest(): array
    {
        /** @var array<string, list<string>> $manifest */
        $manifest = require $this->languagePath() . '/manifest.php';

        return $manifest;
    }

    public function testTheFileLoaderReadsADeclaredLocaleAndDomain(): void
    {
        $loader = new PhpCatalogueLoader($this->languagePath(), $this->manifest());

        $messages = $loader->load('en', 'default');

        self::assertArrayHasKey('app.name', $messages);
        self::assertSame('QuestionAnswer', $messages['app.name']);
    }

    public function testTheFileLoaderReadsAnotherDomain(): void
    {
        $loader = new PhpCatalogueLoader($this->languagePath(), $this->manifest());

        self::assertNotSame([], $loader->load('en', 'validation'));
    }

    public function testAnUndeclaredLocaleIsRefusedBeforeTheFilesystemIsTouched(): void
    {
        $loader = new PhpCatalogueLoader($this->languagePath(), $this->manifest());

        $this->expectException(InvalidArgumentException::class);

        // A request-derived locale must never become a path component.
        $loader->load('../../etc', 'default');
    }

    public function testAnUndeclaredDomainIsRefused(): void
    {
        $loader = new PhpCatalogueLoader($this->languagePath(), $this->manifest());

        $this->expectException(InvalidArgumentException::class);

        $loader->load('en', 'seo');
    }

    public function testADeclaredButMissingFileIsAnError(): void
    {
        $loader = new PhpCatalogueLoader($this->languagePath(), ['xx' => ['default']]);

        $this->expectException(InvalidArgumentException::class);

        $loader->load('xx', 'default');
    }

    public function testDomainsComesFromTheManifestRatherThanADirectoryListing(): void
    {
        $loader = new PhpCatalogueLoader($this->languagePath(), $this->manifest());

        self::assertSame(
            ['default', 'admin', 'installer', 'mail', 'mcp', 'validation'],
            $loader->domains('en')
        );
        self::assertSame([], $loader->domains('fr'), 'an uninstalled locale has no domains');
    }

    public function testTheVersionChangesWhenTheCatalogueChanges(): void
    {
        $first = new CompiledCatalogueLoader(['en' => ['default' => ['a' => 'one']]]);
        $second = new CompiledCatalogueLoader(['en' => ['default' => ['a' => 'two']]]);

        self::assertNotSame($first->version('en'), $second->version('en'));
        self::assertSame($first->version('en'), $first->version('en'));
    }

    public function testTheCompiledLoaderServesFromMemoryAndRefusesUnknownLocaleOrDomain(): void
    {
        $loader = new CompiledCatalogueLoader([
            'en' => ['default' => ['a' => 'one'], 'validation' => ['b' => 'two']],
        ]);

        self::assertSame(['a' => 'one'], $loader->load('en'));
        self::assertSame(['b' => 'two'], $loader->load('en', 'validation'));
        self::assertSame(['default', 'validation'], $loader->domains('en'));

        $this->expectException(InvalidArgumentException::class);

        $loader->load('de');
    }

    public function testTheCompiledLoaderRefusesAnUnknownDomain(): void
    {
        $loader = new CompiledCatalogueLoader(['en' => ['default' => []]]);

        $this->expectException(InvalidArgumentException::class);

        $loader->load('en', 'mail');
    }

    public function testBothLoadersAgreeOnTheDefaultCatalogueVersion(): void
    {
        $fromFile = new PhpCatalogueLoader($this->languagePath(), $this->manifest());
        $fromMemory = new CompiledCatalogueLoader([
            'en' => ['default' => $fromFile->load('en', 'default')],
        ]);

        self::assertSame($fromFile->version('en'), $fromMemory->version('en'));
    }
}
