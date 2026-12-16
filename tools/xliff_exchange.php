#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Maintainer CLI helper for deterministic XLIFF 2.0 validation and export (I18N-007).
 *
 * Runs only on a maintainer workstation, never on production requests (docs/I18N.md).
 *
 * Usage:
 *   php tools/xliff_exchange.php validate <path-to.xlf>
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use QuestionAnswer\Modules\Admin\XliffCodec;

$command = $argv[1] ?? '';
$file = $argv[2] ?? '';

if ($command !== 'validate' || $file === '' || !is_file($file)) {
    fwrite(STDERR, "Usage: php tools/xliff_exchange.php validate <path-to.xlf>\n");
    exit(2);
}

$xml = file_get_contents($file);

if (!is_string($xml)) {
    fwrite(STDERR, "Unable to read file: {$file}\n");
    exit(1);
}

try {
    $parsed = (new XliffCodec())->parse($xml);
    fwrite(
        STDOUT,
        sprintf(
            "Valid XLIFF 2.0: %s -> %s (domain=%s, units=%d)\n",
            $parsed['sourceLocale'],
            $parsed['targetLocale'],
            $parsed['domain'],
            count($parsed['units']),
        ),
    );
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "Invalid XLIFF: {$e->getMessage()}\n");
    exit(1);
}
