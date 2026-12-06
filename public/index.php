<?php

declare(strict_types=1);

/**
 * Front controller.
 *
 * Boots the kernel from compiled artifacts and answers with the install-required
 * page instead of a fatal error when the application has not been installed yet
 * (ADR 0004 D1: no reflection, no directory scan, one artifact read).
 */

use QuestionAnswer\Core\Bootstrap\CompiledArtifactMissing;
use QuestionAnswer\Core\Bootstrap\Kernel;

use function QuestionAnswer\Core\Bootstrap\install_required_page;

$root = dirname(__DIR__);

// Loaded by path, not by autoloader: this function must exist even when vendor/ does not.
require_once $root . '/app/Core/Bootstrap/install-required.php';

$autoload = $root . '/vendor/autoload.php';

if (!is_file($autoload)) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo install_required_page('The dependency autoloader is missing at vendor/autoload.php.');

    exit(1);
}

require $autoload;

try {
    $kernel = Kernel::fromCompiledArtifacts($root . '/storage/compiled');
} catch (CompiledArtifactMissing $missing) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo install_required_page($missing->getMessage());

    exit(1);
}

$kernel->boot();
