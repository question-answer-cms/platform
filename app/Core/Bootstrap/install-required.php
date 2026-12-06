<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Bootstrap;

/**
 * Render the "install required" page.
 *
 * This is a plain function in its own file, not a class, for one specific reason:
 * the front controller must be able to call it **before any autoloader exists**. A
 * source checkout without `vendor/` has to explain what is wrong rather than emit a
 * fatal error, and that is the whole point of the install-required path.
 */
function install_required_page(string $reason): string
{
    $detail = htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<!doctype html>' . "\n"
        . '<html lang="en">' . "\n"
        . '<head>' . "\n"
        . '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<meta name="robots" content="noindex">' . "\n"
        . '<title>QuestionAnswer is not installed</title>' . "\n"
        . '<style>'
        . 'body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;line-height:1.5;'
        . 'max-width:40rem;margin:10vh auto;padding:0 1.5rem;color:#1a1f23;background:#fff}'
        . 'h1{font-size:1.5rem;margin:0 0 .5rem}'
        . 'code{background:#f7f8f8;padding:.1em .35em;border-radius:4px}'
        . '@media (prefers-color-scheme:dark){body{color:#e8ebec;background:#12171a}'
        . 'code{background:#1a2024}}'
        . '</style>' . "\n"
        . '</head>' . "\n"
        . '<body>' . "\n"
        . '<h1>QuestionAnswer is not installed</h1>' . "\n"
        . '<p>' . $detail . '</p>' . "\n"
        . '<p>To finish setting up, either:</p>' . "\n"
        . '<ol>' . "\n"
        . '<li>run the browser installer from the project root, or</li>' . "\n"
        . '<li>for a source checkout, run <code>composer install</code> and the build '
        . 'step that writes <code>storage/compiled/</code>.</li>' . "\n"
        . '</ol>' . "\n"
        . '<p>This page is served with status 503 so a monitor can tell "not installed" '
        . 'apart from "broken".</p>' . "\n"
        . '</body>' . "\n"
        . '</html>' . "\n";
}
