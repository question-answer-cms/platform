<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Admin\LocaleConfigRecord;
use QuestionAnswer\Modules\Admin\LocalizationAdminService;
use QuestionAnswer\Modules\Admin\LocalizationAdminStore;
use QuestionAnswer\Modules\Admin\XliffCodec;
use RuntimeException;

/**
 * Verifies I18N-007: locale enable/disable with default-locale protection, audited message
 * overrides with bidi/HTML/ICU validation and cache invalidation, completeness and stale
 * translation reports, deterministic XLIFF 2.0 export, and XXE-safe XLIFF preview/apply.
 */
final class LocalizationAdminAndXliffTest extends TestCase
{
    /**
     * @var array<string, LocaleConfigRecord>
     */
    private array $locales = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $sourceMessages = [];

    /**
     * @var array<string, array<string, int>>
     */
    private array $sourceRevisions = [];

    /**
     * @var array<string, array<string, array<string, string>>>
     */
    private array $targetMessages = [];

    /**
     * @var array<string, array<string, array<string, int>>>
     */
    private array $targetRevisions = [];

    /**
     * @var list<list<string>>
     */
    private array $invalidatedTagBatches = [];

    /**
     * @var list<array{action: string, actor: ?string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>
     */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->locales = [
            'en' => new LocaleConfigRecord('en', 'English', true, true, 'ltr'),
            'de' => new LocaleConfigRecord('de', 'Deutsch', false, false, 'ltr'),
            'ar' => new LocaleConfigRecord('ar', 'Arabic', false, false, 'rtl'),
        ];

        $this->sourceMessages = [
            'default' => [
                'nav.questions' => 'Questions',
                'nav.ask' => 'Ask a question',
                'answers.count' => '{count, plural, one {# answer} other {# answers}}',
                'footer.privacy' => 'Privacy policy',
            ],
        ];

        $this->sourceRevisions = [
            'default' => [
                'nav.questions' => 2,
                'nav.ask' => 1,
                'answers.count' => 3,
                'footer.privacy' => 1,
            ],
        ];

        $this->targetMessages = [
            'de' => [
                'default' => [
                    'nav.questions' => 'Fragen',
                    'nav.ask' => 'Frage stellen',
                ],
            ],
        ];

        $this->targetRevisions = [
            'de' => [
                'default' => [
                    'nav.questions' => 1, // stale (source is rev 2)
                    'nav.ask' => 1,
                ],
            ],
        ];

        $this->invalidatedTagBatches = [];
        $this->auditEntries = [];
    }

    private function createService(): LocalizationAdminService
    {
        $findLocale = fn (string $locale): ?LocaleConfigRecord => $this->locales[$locale] ?? null;
        $listLocales = fn (): array => array_values($this->locales);
        $setEnabled = function (string $locale, bool $enabled): LocaleConfigRecord {
            $existing = $this->locales[$locale];
            $updated = new LocaleConfigRecord(
                $existing->locale,
                $existing->label,
                $enabled,
                $existing->isDefault,
                $existing->direction,
            );
            $this->locales[$locale] = $updated;

            return $updated;
        };
        $sourceMsgs = fn (string $domain): array => $this->sourceMessages[$domain] ?? [];
        $sourceRevs = fn (string $domain): array => $this->sourceRevisions[$domain] ?? [];
        $targetMsgs = fn (string $locale, string $domain): array => $this->targetMessages[$locale][$domain] ?? [];
        $targetRevs = fn (string $locale, string $domain): array => $this->targetRevisions[$locale][$domain] ?? [];
        $saveOverride = function (
            string $locale,
            string $domain,
            string $key,
            string $message,
            int $sourceRevision,
        ): void {
            $this->targetMessages[$locale][$domain][$key] = $message;
            $this->targetRevisions[$locale][$domain][$key] = $sourceRevision;
        };

        $store = new class (
            $findLocale,
            $listLocales,
            $setEnabled,
            $sourceMsgs,
            $sourceRevs,
            $targetMsgs,
            $targetRevs,
            $saveOverride,
        ) implements LocalizationAdminStore {
            /**
             * @param callable(string): ?LocaleConfigRecord $findLocale
             * @param callable(): list<LocaleConfigRecord> $listLocales
             * @param callable(string, bool): LocaleConfigRecord $setEnabled
             * @param callable(string): array<string, string> $sourceMsgs
             * @param callable(string): array<string, int> $sourceRevs
             * @param callable(string, string): array<string, string> $targetMsgs
             * @param callable(string, string): array<string, int> $targetRevs
             * @param callable(string, string, string, string, int): void $saveOverride
             */
            public function __construct(
                private readonly mixed $findLocale,
                private readonly mixed $listLocales,
                private readonly mixed $setEnabled,
                private readonly mixed $sourceMsgs,
                private readonly mixed $sourceRevs,
                private readonly mixed $targetMsgs,
                private readonly mixed $targetRevs,
                private readonly mixed $saveOverride,
            ) {
            }

            public function findLocale(string $locale): ?LocaleConfigRecord
            {
                return ($this->findLocale)($locale);
            }

            public function listLocales(): array
            {
                return ($this->listLocales)();
            }

            public function setLocaleEnabled(string $locale, bool $enabled): LocaleConfigRecord
            {
                return ($this->setEnabled)($locale, $enabled);
            }

            public function defaultLocale(): string
            {
                return 'en';
            }

            public function sourceMessages(string $domain): array
            {
                return ($this->sourceMsgs)($domain);
            }

            public function sourceRevisions(string $domain): array
            {
                return ($this->sourceRevs)($domain);
            }

            public function targetMessages(string $locale, string $domain): array
            {
                return ($this->targetMsgs)($locale, $domain);
            }

            public function targetRevisions(string $locale, string $domain): array
            {
                return ($this->targetRevs)($locale, $domain);
            }

            public function saveOverride(
                string $locale,
                string $domain,
                string $key,
                string $message,
                int $sourceRevision,
            ): void {
                ($this->saveOverride)($locale, $domain, $key, $message, $sourceRevision);
            }
        };

        $invalidate = function (array $tags): void {
            /** @var list<string> $tags */
            $this->invalidatedTagBatches[] = $tags;
        };

        $cache = new class ($invalidate) implements TaggedCache {
            /**
             * @param callable(list<string>): void $invalidate
             */
            public function __construct(private readonly mixed $invalidate)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }

            public function set(string $key, mixed $value, int $ttlSeconds): bool
            {
                return true;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function has(string $key): bool
            {
                return false;
            }

            public function setWithTags(
                string $key,
                mixed $value,
                int $ttlSeconds,
                array $tags,
                int $staleSeconds = 0,
            ): bool {
                return true;
            }

            public function invalidateTags(array $tags): void
            {
                ($this->invalidate)($tags);
            }
        };

        $recordAudit = function (
            string $action,
            ?string $actor,
            string $targetId,
            string $outcome,
            array $metadata,
        ): void {
            /** @var array<string, scalar|null> $metadata */
            $this->auditEntries[] = [
                'action' => $action,
                'actor' => $actor,
                'targetId' => $targetId,
                'outcome' => $outcome,
                'metadata' => $metadata,
            ];
        };

        $audit = new class ($recordAudit) implements AuditLogger {
            /**
             * @param callable(string, ?string, string, string, array<string, scalar|null>): void $recorder
             */
            public function __construct(private readonly mixed $recorder)
            {
            }

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                ($this->recorder)($action, $actorUserId, $targetId, $outcome, $metadata);
            }
        };

        return new LocalizationAdminService($store, $cache, $audit, new XliffCodec());
    }

    private function admin(): Actor
    {
        return new Actor('u-admin', Actor::STATE_AUTHENTICATED, ['admin']);
    }

    public function testAdminEnablesLocaleAuditsAndProtectsDefaultLocale(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        $enabled = $service->setLocaleEnabled($admin, 'de', true);
        self::assertTrue($enabled->enabled);
        self::assertSame([['locale:de', 'locales']], $this->invalidatedTagBatches);
        self::assertSame('admin.i18n.locale.toggle', $this->auditEntries[0]['action']);
        self::assertSame('success', $this->auditEntries[0]['outcome']);

        try {
            $service->setLocaleEnabled($admin, 'en', false);
            self::fail('Default locale must not be disabled.');
        } catch (RuntimeException) {
            self::assertTrue($this->locales['en']->enabled);
            self::assertSame('default_locale_protected', $this->auditEntries[1]['metadata']['reason']);
        }
    }

    public function testMessageOverrideAuditsInvalidatesCacheAndRejectsUnsafeInput(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        $service->setMessageOverride($admin, 'de', 'default', 'footer.privacy', 'Datenschutz');
        self::assertSame('Datenschutz', $this->targetMessages['de']['default']['footer.privacy']);
        self::assertSame([['locale:de', 'i18n:de:default']], $this->invalidatedTagBatches);
        self::assertSame('admin.i18n.override.update', $this->auditEntries[0]['action']);

        // Rejects unknown key, raw HTML, bidi control character, and unbalanced ICU braces.
        $invalidInputs = [
            ['unknown.key', 'Valid text'],
            ['nav.ask', 'Click <script>alert(1)</script>'],
            ['nav.ask', "Safe\u{202E}spoof"],
            ['answers.count', '{count, plural, one {# Antwort}'],
        ];

        foreach ($invalidInputs as [$key, $text]) {
            try {
                $service->setMessageOverride($admin, 'de', 'default', $key, $text);
                self::fail(sprintf('Unsafe override for key "%s" must be rejected.', $key));
            } catch (InvalidArgumentException) {
                // Expected validation rejection.
            }
        }
    }

    public function testCompletenessAndStaleReportsReflectMissingAndOutdatedKeys(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        $report = $service->completenessReport($admin, 'de', 'default');
        self::assertSame(4, $report->totalKeys);
        self::assertSame(2, $report->translatedKeys);
        self::assertSame(50.0, $report->completenessPercent);
        self::assertSame(['answers.count', 'footer.privacy'], $report->missingKeys);
        self::assertSame(['nav.questions'], $report->staleKeys);

        // Refreshing the stale key clears it from the stale list.
        $service->setMessageOverride($admin, 'de', 'default', 'nav.questions', 'Alle Fragen');
        $after = $service->completenessReport($admin, 'de', 'default');
        self::assertSame([], $after->staleKeys);
    }

    public function testXliffExportIsDeterministicAndSorted(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        $first = $service->exportXliff($admin, 'de', 'default');

        // Reverse key insertion order in the source store; export must stay byte-for-byte identical.
        $this->sourceMessages['default'] = array_reverse($this->sourceMessages['default'], true);
        $second = $service->exportXliff($admin, 'de', 'default');

        self::assertSame($first, $second);
        self::assertStringNotContainsString("\r\n", $first);
        self::assertStringContainsString('version="2.0"', $first);
        self::assertStringContainsString('srcLang="en"', $first);
        self::assertStringContainsString('trgLang="de"', $first);

        $posAnswers = strpos($first, 'id="answers.count"');
        $posFooter = strpos($first, 'id="footer.privacy"');
        $posAsk = strpos($first, 'id="nav.ask"');
        self::assertIsInt($posAnswers);
        self::assertIsInt($posFooter);
        self::assertIsInt($posAsk);
        self::assertLessThan($posFooter, $posAnswers);
        self::assertLessThan($posAsk, $posFooter);
    }

    public function testXliffImportValidatesPreviewsWithoutMutatingAndAppliesWithAudit(): void
    {
        $service = $this->createService();
        $admin = $this->admin();
        $codec = new XliffCodec();

        $validXml = $codec->export('en', 'de', 'default', [
            'nav.questions' => ['source' => 'Questions', 'target' => 'Alle Fragen'],
            'nav.ask' => ['source' => 'Ask a question', 'target' => 'Frage stellen'],
            'footer.privacy' => ['source' => 'Privacy policy', 'target' => 'Datenschutz'],
        ]);

        // Preview does not mutate stored translations.
        $preview = $service->previewXliffImport($admin, $validXml);
        self::assertTrue($preview->isValid());
        self::assertSame(['footer.privacy' => 'Datenschutz'], $preview->additions);
        self::assertSame(
            ['nav.questions' => ['previous' => 'Fragen', 'next' => 'Alle Fragen']],
            $preview->updates,
        );
        self::assertSame(['nav.ask'], $preview->unchanged);
        self::assertArrayNotHasKey('footer.privacy', $this->targetMessages['de']['default']);

        // Apply mutates, invalidates cache, and audits.
        $applied = $service->applyXliffImport($admin, $validXml);
        self::assertTrue($applied->isValid());
        self::assertSame('Datenschutz', $this->targetMessages['de']['default']['footer.privacy']);
        self::assertSame('Alle Fragen', $this->targetMessages['de']['default']['nav.questions']);
        self::assertSame('admin.i18n.xliff.import', $this->auditEntries[0]['action']);
        self::assertSame('success', $this->auditEntries[0]['outcome']);
        self::assertSame(1, $this->auditEntries[0]['metadata']['added']);
        self::assertSame(1, $this->auditEntries[0]['metadata']['updated']);
    }

    public function testXliffImportRejectsXxeAndValidationErrorsFailClosed(): void
    {
        $service = $this->createService();
        $admin = $this->admin();

        $xxe = '<?xml version="1.0"?><!DOCTYPE xliff [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en" trgLang="de">'
            . '<file id="default"><unit id="nav.ask"><segment><source>a</source><target>&xxe;</target></segment></unit></file>'
            . '</xliff>';

        try {
            $service->previewXliffImport($admin, $xxe);
            self::fail('XXE DOCTYPE/ENTITY payload must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('DOCTYPE', $e->getMessage());
        }

        $badXml = (new XliffCodec())->export('en', 'de', 'default', [
            'footer.privacy' => ['source' => 'Privacy policy', 'target' => 'Datenschutz'],
            'nonexistent.key' => ['source' => 'Nope', 'target' => 'Nope'],
        ]);

        $preview = $service->previewXliffImport($admin, $badXml);
        self::assertFalse($preview->isValid());
        self::assertNotEmpty($preview->errors);

        try {
            $service->applyXliffImport($admin, $badXml);
            self::fail('Invalid XLIFF batch must not partially apply.');
        } catch (InvalidArgumentException) {
            self::assertArrayNotHasKey('footer.privacy', $this->targetMessages['de']['default']);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
            self::assertSame('validation_failed', $this->auditEntries[0]['metadata']['reason']);
        }
    }

    /**
     * @return iterable<string, array{Actor}>
     */
    public static function nonAdminActorProvider(): iterable
    {
        yield 'anonymous' => [Actor::anonymous()];
        yield 'member' => [new Actor('u-mem', Actor::STATE_AUTHENTICATED, ['member'])];
        yield 'editor' => [new Actor('u-ed', Actor::STATE_AUTHENTICATED, ['editor'])];
        yield 'pending MFA admin' => [new Actor('u-admin', Actor::STATE_PENDING_MFA, ['admin'])];
        yield 'bearer token admin' => [
            new Actor('u-admin', Actor::STATE_AUTHENTICATED, ['admin'], tokenScopes: ['admin:write']),
        ];
    }

    #[DataProvider('nonAdminActorProvider')]
    public function testNonAdminActorsAreDeniedAndAudited(Actor $actor): void
    {
        $service = $this->createService();

        try {
            $service->setLocaleEnabled($actor, 'de', true);
            self::fail('Non-admin actor must be denied locale management.');
        } catch (RuntimeException) {
            self::assertFalse($this->locales['de']->enabled);
            self::assertCount(1, $this->auditEntries);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
            self::assertSame('forbidden', $this->auditEntries[0]['metadata']['reason']);
        }
    }
}
