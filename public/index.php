<?php

declare(strict_types=1);

/**
 * Front controller.
 *
 * Boots the kernel from compiled artifacts and answers with the install-required
 * page instead of a fatal error when the application has not been installed yet
 * (ADR 0004 D1: no reflection, no directory scan, one artifact read).
 *
 * Nothing on this path may disclose a server path: the page is served to anonymous
 * visitors, so the absolute artifact path stays in the exception for CLI diagnostics
 * and never reaches the response body.
 */

use QuestionAnswer\Core\Bootstrap\CompiledArtifactMissing;
use QuestionAnswer\Core\Bootstrap\Kernel;

use function QuestionAnswer\Core\Bootstrap\install_required_page;

$root = dirname(__DIR__);

// Loaded by path, not by autoloader: this function must exist even when vendor/ does not.
require_once $root . '/app/Core/Bootstrap/install-required.php';

/**
 * Emit the install-required page with the headers every 503 response needs.
 *
 * `no-store` keeps a proxy or CDN from caching "not installed" and serving it after
 * the installation completes; `nosniff` stops a browser from second-guessing the
 * declared content type.
 */
$emitInstallPage = static function (string $reason): void {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo install_required_page($reason);
};

$autoload = $root . '/vendor/autoload.php';

if (!is_file($autoload)) {
    $emitInstallPage('The dependency autoloader is missing. Run "composer install" in the project root.');

    exit(1);
}

require $autoload;

try {
    $kernel = Kernel::fromCompiledArtifacts($root . '/storage/compiled');
} catch (CompiledArtifactMissing) {
    // Deliberately generic: the exception message names an absolute path, which is
    // useful on the CLI and must not be shown to a visitor.
    $emitInstallPage('Compiled configuration artifacts are missing or invalid.');

    exit(1);
}

$kernel->boot();
