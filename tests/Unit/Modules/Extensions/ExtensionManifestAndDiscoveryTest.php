<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Modules\Extensions\DiscoveredExtension;
use QuestionAnswer\Modules\Extensions\DiscoveryResult;
use QuestionAnswer\Modules\Extensions\ExtensionDiscovery;
use QuestionAnswer\Modules\Extensions\ExtensionManifestValidator;
use QuestionAnswer\Modules\Extensions\ManifestRejected;
use QuestionAnswer\Modules\Extensions\VersionConstraint;

#[CoversClass(ExtensionManifestValidator::class)]
#[CoversClass(ExtensionDiscovery::class)]
#[CoversClass(VersionConstraint::class)]
#[CoversClass(ManifestRejected::class)]
#[CoversClass(DiscoveredExtension::class)]
#[CoversClass(DiscoveryResult::class)]
final class ExtensionManifestAndDiscoveryTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qa-ext-disc-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeExtension(string $folder, array $manifest): void
    {
        $dir = $this->tempDir . DIRECTORY_SEPARATOR . $folder;
        mkdir($dir, 0700, true);
        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'extension.json',
            json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
        );
    }

    public function testCommittedJsonSchemaIsValidAndMatchesExtensionTypes(): void
    {
        $raw = file_get_contents(ExtensionManifestValidator::schemaPath());
        self::assertIsString($raw);

        $schema = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);
        self::assertFalse($schema['additionalProperties'] ?? true);
        self::assertSame(ExtensionManifest::VALID_TYPES, $schema['properties']['type']['enum'] ?? null);
    }

    public function testValidatesExecutablePluginAndDataOnlyLanguagePackManifests(): void
    {
        $validator = new ExtensionManifestValidator();

        $plugin = $validator->validateArray([
            'id' => 'acme/sitemap-extra',
            'name' => 'Sitemap Extra',
            'version' => '1.2.0',
            'type' => 'plugin',
            'core' => '^0.4.0',
            'php' => '~8.5.0',
            'license' => 'Apache-2.0',
            'entrypoint' => 'Acme\\SitemapExtra\\SitemapModule',
            'dependencies' => ['acme/core-helpers' => '>=1.0.0 <2.0.0'],
            'capabilities' => ['routes', 'sitemap.source'],
        ], '0.4.2', '8.5.13');

        self::assertSame('acme/sitemap-extra', $plugin->id);
        self::assertSame('plugin', $plugin->type);
        self::assertSame('Acme\\SitemapExtra\\SitemapModule', $plugin->entrypoint);
        self::assertSame(['acme/core-helpers' => '>=1.0.0 <2.0.0'], $plugin->dependencies);
        self::assertSame(['routes', 'sitemap.source'], $plugin->capabilities);

        $langPack = $validator->validateArray([
            'id' => 'acme/lang-de',
            'name' => 'German Language Pack',
            'version' => '1.0.0',
            'type' => 'languages',
            'core' => '^0.4',
            'php' => '>=8.5.0',
            'license' => 'MIT',
            'entrypoint' => null,
            'capabilities' => ['i18n.catalogue'],
        ], '0.4.2', '8.5.13');

        self::assertSame('languages', $langPack->type);
        self::assertNull($langPack->entrypoint);
    }

    public function testRefusesRequestTimeDiscoveryFailClosed(): void
    {
        $discovery = new ExtensionDiscovery();

        try {
            $discovery->discover($this->tempDir, '0.4.0', '8.5.13', isInstallTime: false);
            self::fail('Expected request-time discovery to be refused.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_REQUEST_TIME_FORBIDDEN, $e->reasonCode);
        }
    }

    public function testRefusesMalformedJsonUnknownPropertyAndInvalidFields(): void
    {
        $validator = new ExtensionManifestValidator();

        try {
            $validator->validateJson('{not-json', '0.4.0', '8.5.13');
            self::fail('Expected invalid JSON refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_INVALID_JSON, $e->reasonCode);
        }

        try {
            $validator->validateArray([
                'id' => 'acme/extra',
                'name' => 'Extra',
                'version' => '1.0.0',
                'type' => 'plugin',
                'core' => '^0.4',
                'php' => '~8.5.0',
                'license' => 'MIT',
                'entrypoint' => 'Acme\\Extra\\Module',
                'unexpected_key' => true,
            ], '0.4.0', '8.5.13');
            self::fail('Expected unknown property refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_SCHEMA_VIOLATION, $e->reasonCode);
        }

        try {
            $validator->validateArray([
                'id' => 'acme/self-dep',
                'name' => 'Self Dep',
                'version' => '1.0.0',
                'type' => 'plugin',
                'core' => '^0.4',
                'php' => '~8.5.0',
                'license' => 'MIT',
                'entrypoint' => 'Acme\\SelfDep\\Module',
                'dependencies' => ['acme/self-dep' => '^1.0'],
            ], '0.4.0', '8.5.13');
            self::fail('Expected self-dependency refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_SCHEMA_VIOLATION, $e->reasonCode);
        }
    }

    public function testRefusesLanguagePackWithEntrypointAndExecutableWithoutEntrypoint(): void
    {
        $validator = new ExtensionManifestValidator();

        try {
            $validator->validateArray([
                'id' => 'acme/lang-fr',
                'name' => 'French Pack',
                'version' => '1.0.0',
                'type' => 'languages',
                'core' => '^0.4',
                'php' => '~8.5.0',
                'license' => 'MIT',
                'entrypoint' => 'Acme\\Evil\\Backdoor',
            ], '0.4.0', '8.5.13');
            self::fail('Expected language pack entrypoint refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT, $e->reasonCode);
        }

        try {
            $validator->validateArray([
                'id' => 'acme/no-entry',
                'name' => 'Missing Entrypoint',
                'version' => '1.0.0',
                'type' => 'plugin',
                'core' => '^0.4',
                'php' => '~8.5.0',
                'license' => 'MIT',
            ], '0.4.0', '8.5.13');
            self::fail('Expected missing entrypoint refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_MISSING_ENTRYPOINT, $e->reasonCode);
        }
    }

    public function testRefusesIncompatibleCoreAndPhpConstraints(): void
    {
        $validator = new ExtensionManifestValidator();

        try {
            $validator->validateArray([
                'id' => 'acme/future',
                'name' => 'Future Core',
                'version' => '1.0.0',
                'type' => 'plugin',
                'core' => '>=1.0.0',
                'php' => '~8.5.0',
                'license' => 'MIT',
                'entrypoint' => 'Acme\\Future\\Module',
            ], '0.4.0', '8.5.13');
            self::fail('Expected incompatible core refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_INCOMPATIBLE_CORE, $e->reasonCode);
        }

        try {
            $validator->validateArray([
                'id' => 'acme/php9',
                'name' => 'Future PHP',
                'version' => '1.0.0',
                'type' => 'plugin',
                'core' => '^0.4',
                'php' => '>=9.0.0',
                'license' => 'MIT',
                'entrypoint' => 'Acme\\Php9\\Module',
            ], '0.4.0', '8.5.13');
            self::fail('Expected incompatible PHP refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_INCOMPATIBLE_PHP, $e->reasonCode);
        }
    }

    public function testDiscoveryFindsValidExtensionsAndRefusesDuplicatesMissingAndIncompatibleManifests(): void
    {
        $this->writeExtension('01-alpha', [
            'id' => 'acme/alpha',
            'name' => 'Alpha Plugin',
            'version' => '1.0.0',
            'type' => 'plugin',
            'core' => '^0.4',
            'php' => '~8.5.0',
            'license' => 'Apache-2.0',
            'entrypoint' => 'Acme\\Alpha\\AlphaModule',
        ]);

        // Duplicate ID in a second folder.
        $this->writeExtension('02-alpha-dup', [
            'id' => 'acme/alpha',
            'name' => 'Alpha Duplicate',
            'version' => '1.1.0',
            'type' => 'plugin',
            'core' => '^0.4',
            'php' => '~8.5.0',
            'license' => 'Apache-2.0',
            'entrypoint' => 'Acme\\AlphaDup\\AlphaModule',
        ]);

        // Incompatible core version.
        $this->writeExtension('03-incompatible', [
            'id' => 'acme/old',
            'name' => 'Old Plugin',
            'version' => '1.0.0',
            'type' => 'plugin',
            'core' => '^0.1',
            'php' => '~8.5.0',
            'license' => 'MIT',
            'entrypoint' => 'Acme\\Old\\OldModule',
        ]);

        // Missing extension.json.
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . '04-empty', 0700, true);

        // Valid language pack.
        $this->writeExtension('05-lang-es', [
            'id' => 'acme/lang-es',
            'name' => 'Spanish Pack',
            'version' => '1.0.0',
            'type' => 'languages',
            'core' => '^0.4',
            'php' => '~8.5.0',
            'license' => 'MIT',
        ]);

        $discovery = new ExtensionDiscovery();
        $result = $discovery->discover($this->tempDir, '0.4.1', '8.5.13', isInstallTime: true);

        self::assertCount(2, $result->discovered);
        self::assertSame('acme/alpha', $result->discovered[0]->manifest->id);
        self::assertSame('acme/lang-es', $result->discovered[1]->manifest->id);

        self::assertCount(3, $result->refused);
        self::assertSame(ManifestRejected::REASON_DUPLICATE_ID, $result->refused['02-alpha-dup']->reasonCode);
        self::assertSame(ManifestRejected::REASON_INCOMPATIBLE_CORE, $result->refused['03-incompatible']->reasonCode);
        self::assertSame(ManifestRejected::REASON_INVALID_DIRECTORY, $result->refused['04-empty']->reasonCode);
    }

    public function testVersionConstraintSupportsRangesAndOrBranches(): void
    {
        self::assertTrue(VersionConstraint::matches('0.4.5', '^0.4'));
        self::assertFalse(VersionConstraint::matches('0.5.0', '^0.4'));
        self::assertTrue(VersionConstraint::matches('8.5.13', '~8.5.0'));
        self::assertFalse(VersionConstraint::matches('8.6.0', '~8.5.0'));
        self::assertTrue(VersionConstraint::matches('1.2.3', '>=1.0.0 <2.0.0'));
        self::assertTrue(VersionConstraint::matches('2.0.0', '^1.0 || ^2.0'));
        self::assertFalse(VersionConstraint::isValid('not-a-constraint'));
    }
}
