<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Extensions\AtomicBuildPointerRecompiler;
use QuestionAnswer\Modules\Extensions\ExtensionLifecycleService;
use QuestionAnswer\Modules\Extensions\ExtensionRecord;
use QuestionAnswer\Modules\Extensions\ExtensionStateStore;
use QuestionAnswer\Modules\Extensions\LanguagePackConflict;
use QuestionAnswer\Modules\Extensions\LanguagePackDescriptor;
use QuestionAnswer\Modules\Extensions\LanguagePackManager;
use QuestionAnswer\Modules\Extensions\ManifestRejected;

#[CoversClass(LanguagePackManager::class)]
#[CoversClass(LanguagePackDescriptor::class)]
#[CoversClass(LanguagePackConflict::class)]
final class LanguagePackExtensionTest extends TestCase
{
    private const NOW = 1_797_000_000;

    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qa-ext-i18n-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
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
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    private function adminWithSudo(): Actor
    {
        return new Actor('admin-1', Actor::STATE_AUTHENTICATED, ['admin'], null, self::NOW + 300);
    }

    private function langManifest(string $id): ExtensionManifest
    {
        return new ExtensionManifest(
            id: $id,
            name: 'Lang Pack ' . $id,
            version: '1.0.0',
            type: 'languages',
            coreConstraint: '^0.4',
            phpConstraint: '~8.5.0',
            license: 'Apache-2.0',
            entrypoint: null,
            capabilities: ['i18n.catalogue'],
        );
    }

    private function makeManager(): LanguagePackManager
    {
        $store = new class () implements ExtensionStateStore {
            /** @var array<string, ExtensionRecord> */
            private array $records = [];

            public function find(string $id): ?ExtensionRecord
            {
                return $this->records[$id] ?? null;
            }

            public function all(): array
            {
                return $this->records;
            }

            public function save(ExtensionRecord $record): void
            {
                $this->records[$record->manifest->id] = $record;
            }

            public function delete(string $id): void
            {
                unset($this->records[$id]);
            }
        };

        $audit = new class () implements AuditLogger {
            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
            }
        };

        $recompiler = new AtomicBuildPointerRecompiler($this->tempDir . '/compiled');
        $lifecycle = new ExtensionLifecycleService($store, $recompiler, $audit);

        return new LanguagePackManager($lifecycle, $store);
    }

    public function testResolvesConflictsByDeclaredPrecedenceRegardlessOfLoadOrderAndLeavesNoOrphansOnUninstall(): void
    {
        $lowPack = new LanguagePackDescriptor(
            manifest: $this->langManifest('acme/lang-de-base'),
            locale: 'de',
            domains: ['default'],
            precedence: 10,
            catalogues: [
                'default' => [
                    'question.ask' => 'Frage stellen',
                    'question.reply' => 'Antworten',
                ],
            ],
        );

        $highPack = new LanguagePackDescriptor(
            manifest: $this->langManifest('acme/lang-de-formal'),
            locale: 'de',
            domains: ['default'],
            precedence: 50,
            catalogues: [
                'default' => [
                    'question.ask' => 'Eine Frage einreichen',
                    'question.formal_only' => 'Offizielle Antwort',
                ],
            ],
        );

        // Install HIGH precedence first, then LOW precedence -> HIGH must still win (not load order).
        $manager = $this->makeManager();
        $admin = $this->adminWithSudo();

        $manager->installAndActivate($admin, $highPack, self::NOW);
        $manager->installAndActivate($admin, $lowPack, self::NOW + 1);

        $resolved = $manager->resolveCatalogue('de', 'default');

        self::assertSame([
            'question.ask' => 'Eine Frage einreichen',
            'question.formal_only' => 'Offizielle Antwort',
            'question.reply' => 'Antworten',
        ], $resolved['messages']);

        self::assertCount(1, $resolved['conflicts']);
        self::assertSame('question.ask', $resolved['conflicts'][0]->key);
        self::assertSame('acme/lang-de-formal', $resolved['conflicts'][0]->winningPackId);
        self::assertSame('acme/lang-de-base', $resolved['conflicts'][0]->overriddenPackId);

        // Uninstall highPack -> zero orphan keys remain and base pack's value cleanly surfaces.
        $manager->uninstall($admin, 'acme/lang-de-formal', self::NOW + 2);
        $afterUninstall = $manager->resolveCatalogue('de', 'default');

        self::assertSame([
            'question.ask' => 'Frage stellen',
            'question.reply' => 'Antworten',
        ], $afterUninstall['messages']);
        self::assertSame([], $afterUninstall['conflicts']);
        self::assertArrayNotHasKey('question.formal_only', $afterUninstall['messages']);
    }

    public function testRefusesNonLanguageManifestInvalidLocaleHtmlBidiAndPhpFilesFailClosed(): void
    {
        $pluginManifest = new ExtensionManifest(
            id: 'acme/not-lang',
            name: 'Not Lang',
            version: '1.0.0',
            type: 'plugin',
            coreConstraint: '^0.4',
            phpConstraint: '~8.5.0',
            license: 'MIT',
            entrypoint: 'Acme\\NotLang\\Module',
        );

        try {
            new LanguagePackDescriptor($pluginManifest, 'de', ['default'], 10, ['default' => ['a.b' => 'Ok']]);
            self::fail('Expected non-language type refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT, $e->reasonCode);
        }

        // Invalid locale tag refused (SEC-C-07).
        try {
            new LanguagePackDescriptor($this->langManifest('acme/bad-loc'), '../de', ['default'], 10, []);
            self::fail('Expected invalid locale refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_SCHEMA_VIOLATION, $e->reasonCode);
        }

        // Raw HTML in catalogue refused.
        try {
            new LanguagePackDescriptor(
                $this->langManifest('acme/html-xss'),
                'de',
                ['default'],
                10,
                ['default' => ['question.ask' => '<script>alert(1)</script>']]
            );
            self::fail('Expected HTML refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_SCHEMA_VIOLATION, $e->reasonCode);
        }

        // Bidi spoofing controls refused.
        try {
            new LanguagePackDescriptor(
                $this->langManifest('acme/bidi'),
                'de',
                ['default'],
                10,
                ['default' => ['question.ask' => "Frage\u{202E}txt"]]
            );
            self::fail('Expected bidi control refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_SCHEMA_VIOLATION, $e->reasonCode);
        }

        // Executable PHP file inside language pack directory refused.
        $packDir = $this->tempDir . '/pack-with-php';
        mkdir($packDir, 0700, true);
        file_put_contents($packDir . '/backdoor.php', '<?php echo 1;');

        $manager = $this->makeManager();
        try {
            $manager->assertNoExecutablePhpFiles($packDir);
            self::fail('Expected PHP file refusal in data-only language pack.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT, $e->reasonCode);
        }
    }
}
