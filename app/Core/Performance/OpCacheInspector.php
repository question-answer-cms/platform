<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Performance;

/**
 * Reads the host's OPcache configuration and judges it against the documented baseline.
 *
 * The **baseline** is stock shared hosting: OPcache enabled, 128 MB of cache and room for 10,000
 * compiled files. Those are the defaults HOST-001 measured, so meeting the budget cannot depend on
 * anything more. Everything above them is an uplift for a dedicated host, reported so an operator
 * knows what is available rather than told what they must change.
 *
 * `opcache.validate_timestamps` is the one recommendation that differs by environment: leaving it
 * on is correct in development and costs a stat per file per request in production, where a deploy
 * should reset the cache anyway.
 *
 * The ini reader is injectable, which is what lets the judgement be tested without a `php.ini`.
 */
final class OpCacheInspector
{
    public const BASELINE_MEMORY_MB = 128;

    public const BASELINE_MAX_FILES = 10000;

    public const UPLIFT_MEMORY_MB = 256;

    public const UPLIFT_MAX_FILES = 20000;

    public const UPLIFT_INTERNED_STRINGS_MB = 16;

    /**
     * @param callable(string): (string|false)|null $iniGet
     */
    public function inspect(?callable $iniGet = null): OpCacheSettings
    {
        $read = $iniGet ?? static fn (string $key): string|false => ini_get($key);

        return new OpCacheSettings(
            enabled: self::toBool($read('opcache.enable')),
            cliEnabled: self::toBool($read('opcache.enable_cli')),
            memoryMb: self::toMegabytes($read('opcache.memory_consumption')),
            maxAcceleratedFiles: (int) self::toNumber($read('opcache.max_accelerated_files')),
            internedStringsMb: self::toMegabytes($read('opcache.interned_strings_buffer')),
            validateTimestamps: self::toBool($read('opcache.validate_timestamps'), true),
            revalidateFreqSeconds: (int) self::toNumber($read('opcache.revalidate_freq')),
            jit: self::toString($read('opcache.jit'), 'disable'),
            jitBufferMb: self::toMegabytes($read('opcache.jit_buffer_size')),
            preloadFile: self::toNullable($read('opcache.preload')),
            fileCache: self::toNullable($read('opcache.file_cache')),
        );
    }

    public function assess(OpCacheSettings $settings, bool $production = true): OpCacheAssessment
    {
        $warnings = [];
        $uplifts = [];

        if (!$settings->enabled) {
            $warnings[] = 'OPcache is not enabled: every request recompiles the framework, and the shared-hosting budget cannot be met.';
        }

        $baselineMet = $settings->enabled
            && $settings->memoryMb >= self::BASELINE_MEMORY_MB
            && $settings->maxAcceleratedFiles >= self::BASELINE_MAX_FILES;

        if ($settings->enabled && $settings->memoryMb < self::BASELINE_MEMORY_MB) {
            $warnings[] = sprintf(
                'opcache.memory_consumption is %d MB, below the %d MB baseline; compilation will evict under load.',
                $settings->memoryMb,
                self::BASELINE_MEMORY_MB
            );
        }

        if ($settings->enabled && $settings->maxAcceleratedFiles < self::BASELINE_MAX_FILES) {
            $warnings[] = sprintf(
                'opcache.max_accelerated_files is %d, below the %d baseline; the framework plus modules will not fit.',
                $settings->maxAcceleratedFiles,
                self::BASELINE_MAX_FILES
            );
        }

        if ($settings->memoryMb < self::UPLIFT_MEMORY_MB) {
            $uplifts[] = [
                'setting' => 'opcache.memory_consumption',
                'current' => $settings->memoryMb . 'M',
                'recommended' => self::UPLIFT_MEMORY_MB . 'M',
                'reason' => 'A larger cache holds every compiled file without eviction on a busy host.',
            ];
        }

        if ($settings->maxAcceleratedFiles < self::UPLIFT_MAX_FILES) {
            $uplifts[] = [
                'setting' => 'opcache.max_accelerated_files',
                'current' => (string) $settings->maxAcceleratedFiles,
                'recommended' => (string) self::UPLIFT_MAX_FILES,
                'reason' => 'Framework, modules and extensions together exceed the stock limit.',
            ];
        }

        if ($settings->internedStringsMb < self::UPLIFT_INTERNED_STRINGS_MB) {
            $uplifts[] = [
                'setting' => 'opcache.interned_strings_buffer',
                'current' => $settings->internedStringsMb . 'M',
                'recommended' => self::UPLIFT_INTERNED_STRINGS_MB . 'M',
                'reason' => 'Catalogue and route identifiers are interned strings; 8 MB is the stock default.',
            ];
        }

        if ($production && $settings->validateTimestamps) {
            $uplifts[] = [
                'setting' => 'opcache.validate_timestamps',
                'current' => '1',
                'recommended' => '0',
                'reason' => 'Avoids a stat per compiled file per request; a deploy resets the cache anyway.',
            ];
        }

        return new OpCacheAssessment(
            baselineMet: $baselineMet,
            uplifts: $uplifts,
            warnings: $warnings,
            preloadAvailable: $settings->preloadConfigured(),
            fileCacheAvailable: $settings->fileCacheConfigured(),
        );
    }

    private static function toBool(string|false $value, bool $default = false): bool
    {
        if ($value === false) {
            return $default;
        }

        return in_array(strtolower(trim($value)), ['1', 'on', 'true', 'yes'], true);
    }

    private static function toNumber(string|false $value): int
    {
        if ($value === false) {
            return 0;
        }

        return (int) trim($value);
    }

    private static function toMegabytes(string|false $value): int
    {
        if ($value === false || trim($value) === '') {
            return 0;
        }

        $trimmed = strtoupper(trim($value));

        if (str_ends_with($trimmed, 'G')) {
            return (int) $trimmed * 1024;
        }

        return (int) $trimmed;
    }

    private static function toString(string|false $value, string $default): string
    {
        return $value === false || trim($value) === '' ? $default : trim($value);
    }

    private static function toNullable(string|false $value): ?string
    {
        return $value === false || trim($value) === '' ? null : trim($value);
    }
}
