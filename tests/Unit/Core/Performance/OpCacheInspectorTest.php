<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Performance;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Performance\OpCacheAssessment;
use QuestionAnswer\Core\Performance\OpCacheInspector;
use QuestionAnswer\Core\Performance\OpCacheSettings;

#[CoversClass(OpCacheInspector::class)]
#[CoversClass(OpCacheSettings::class)]
#[CoversClass(OpCacheAssessment::class)]
final class OpCacheInspectorTest extends TestCase
{
    /**
     * The stock values HOST-001 measured on shared hosting.
     *
     * @var array<string, string>
     */
    private const STOCK = [
        'opcache.enable' => '1',
        'opcache.enable_cli' => '0',
        'opcache.memory_consumption' => '128',
        'opcache.max_accelerated_files' => '10000',
        'opcache.interned_strings_buffer' => '8',
        'opcache.validate_timestamps' => '1',
        'opcache.revalidate_freq' => '2',
        'opcache.jit' => 'disable',
        'opcache.jit_buffer_size' => '0',
    ];

    /**
     * @param array<string, string> $values
     *
     * @return callable(string): (string|false)
     */
    private function reader(array $values): callable
    {
        return static fn (string $key): string|false => $values[$key] ?? false;
    }

    public function testItReadsTheStockConfiguration(): void
    {
        $settings = (new OpCacheInspector())->inspect($this->reader(self::STOCK));

        self::assertTrue($settings->enabled);
        self::assertFalse($settings->cliEnabled);
        self::assertSame(128, $settings->memoryMb);
        self::assertSame(10000, $settings->maxAcceleratedFiles);
        self::assertSame(8, $settings->internedStringsMb);
        self::assertTrue($settings->validateTimestamps);
        self::assertSame(2, $settings->revalidateFreqSeconds);
        self::assertSame('disable', $settings->jit);
        self::assertFalse($settings->preloadConfigured());
    }

    public function testTheStockConfigurationMeetsTheBaseline(): void
    {
        $assessment = (new OpCacheInspector())->assess(
            (new OpCacheInspector())->inspect($this->reader(self::STOCK))
        );

        self::assertTrue($assessment->baselineMet, 'the baseline must be reachable with stock opcache only');
        self::assertSame([], $assessment->warnings);
    }

    public function testTheStockConfigurationStillReportsEveryUplift(): void
    {
        $assessment = (new OpCacheInspector())->assess(
            (new OpCacheInspector())->inspect($this->reader(self::STOCK))
        );

        self::assertSame(
            [
                'opcache.memory_consumption',
                'opcache.max_accelerated_files',
                'opcache.interned_strings_buffer',
                'opcache.validate_timestamps',
            ],
            $assessment->upliftSettings()
        );
    }

    public function testAGenerousHostHasNoUpliftsLeft(): void
    {
        $assessment = (new OpCacheInspector())->assess((new OpCacheInspector())->inspect($this->reader([
            'opcache.enable' => 'On',
            'opcache.memory_consumption' => '512',
            'opcache.max_accelerated_files' => '50000',
            'opcache.interned_strings_buffer' => '32',
            'opcache.validate_timestamps' => '0',
        ])));

        self::assertTrue($assessment->baselineMet);
        self::assertSame([], $assessment->uplifts);
    }

    public function testDisabledOpCacheFailsTheBaselineWithAWarning(): void
    {
        $assessment = (new OpCacheInspector())->assess((new OpCacheInspector())->inspect($this->reader([
            'opcache.enable' => '0',
        ])));

        self::assertFalse($assessment->baselineMet);
        self::assertStringContainsString('not enabled', implode(' ', $assessment->warnings));
    }

    public function testMemoryBelowTheFloorFailsTheBaseline(): void
    {
        $assessment = (new OpCacheInspector())->assess((new OpCacheInspector())->inspect($this->reader([
            'opcache.enable' => '1',
            'opcache.memory_consumption' => '64',
            'opcache.max_accelerated_files' => '10000',
        ])));

        self::assertFalse($assessment->baselineMet);
        self::assertStringContainsString('below the 128 MB baseline', implode(' ', $assessment->warnings));
    }

    public function testFewerAcceleratedFilesThanTheBaselineFailsIt(): void
    {
        $assessment = (new OpCacheInspector())->assess((new OpCacheInspector())->inspect($this->reader([
            'opcache.enable' => '1',
            'opcache.memory_consumption' => '128',
            'opcache.max_accelerated_files' => '2000',
        ])));

        self::assertFalse($assessment->baselineMet);
    }

    public function testPreloadingIsReportedAndNeverChangesTheBaseline(): void
    {
        $inspector = new OpCacheInspector();

        $without = $inspector->assess($inspector->inspect($this->reader(self::STOCK)));
        $with = $inspector->assess($inspector->inspect($this->reader(self::STOCK + [
            'opcache.preload' => '/srv/app/preload.php',
        ])));

        self::assertFalse($without->preloadAvailable);
        self::assertTrue($with->preloadAvailable);
        self::assertSame(
            $without->baselineMet,
            $with->baselineMet,
            'preloading is an uplift, so it must not decide whether the baseline is met'
        );
    }

    public function testTheTimestampCheckIsAnUpliftOnlyInProduction(): void
    {
        $inspector = new OpCacheInspector();
        $settings = $inspector->inspect($this->reader(self::STOCK));

        self::assertContains('opcache.validate_timestamps', $inspector->assess($settings, true)->upliftSettings());
        self::assertNotContains('opcache.validate_timestamps', $inspector->assess($settings, false)->upliftSettings());
    }

    public function testIniValuesAreParsedInTheirSeveralForms(): void
    {
        $settings = (new OpCacheInspector())->inspect($this->reader([
            'opcache.enable' => 'On',
            'opcache.memory_consumption' => '1G',
            'opcache.max_accelerated_files' => '20000',
            'opcache.jit_buffer_size' => '64M',
            'opcache.preload' => '   ',
            'opcache.file_cache' => '/var/cache/opcache',
        ]));

        self::assertTrue($settings->enabled);
        self::assertSame(1024, $settings->memoryMb);
        self::assertSame(64, $settings->jitBufferMb);
        self::assertNull($settings->preloadFile, 'a blank preload path means no preload');
        self::assertTrue($settings->fileCacheConfigured());
    }

    public function testMissingIniValuesFallBackToConservativeDefaults(): void
    {
        $settings = (new OpCacheInspector())->inspect($this->reader([]));

        self::assertFalse($settings->enabled);
        self::assertSame(0, $settings->memoryMb);
        self::assertSame('disable', $settings->jit);
        self::assertTrue($settings->validateTimestamps, 'an unknown host is assumed to validate timestamps');
    }

    public function testAFileCacheIsReportedSeparatelyFromPreload(): void
    {
        $assessment = (new OpCacheInspector())->assess((new OpCacheInspector())->inspect($this->reader([
            'opcache.enable' => '1',
            'opcache.memory_consumption' => '128',
            'opcache.max_accelerated_files' => '10000',
            'opcache.file_cache' => '/var/cache/opcache',
        ])));

        self::assertTrue($assessment->fileCacheAvailable);
        self::assertFalse($assessment->preloadAvailable);
    }

    public function testInspectingTheRealEnvironmentDoesNotThrow(): void
    {
        $inspector = new OpCacheInspector();

        $settings = $inspector->inspect();
        $assessment = $inspector->assess($settings);

        // The verdict must follow from the settings, whatever this machine happens to have.
        self::assertSame(
            $settings->enabled
                && $settings->memoryMb >= OpCacheInspector::BASELINE_MEMORY_MB
                && $settings->maxAcceleratedFiles >= OpCacheInspector::BASELINE_MAX_FILES,
            $assessment->baselineMet
        );
    }
}
