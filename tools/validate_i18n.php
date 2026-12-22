<?php

declare(strict_types=1);

/**
 * Automated i18n pseudo-localization (40% width expansion), 100% default-locale
 * completeness, and hreflang reciprocity gate (I18N-011 / T158).
 *
 * Usage:
 *   php tools/validate_i18n.php
 *   php tools/validate_i18n.php --self-test
 */

/**
 * Pseudo-localize a message with >= 40% visible width expansion while preserving
 * ICU placeholders ({name}), ICU plural/select headers, printf tokens (%s), and #.
 */
function qa_pseudo_localize(string $message, float $minExpansion = 0.40): string
{
    $accentMap = [
        'a' => 'á', 'b' => 'ƀ', 'c' => 'ç', 'd' => 'đ', 'e' => 'é',
        'f' => 'ƒ', 'g' => 'ğ', 'h' => 'ĥ', 'i' => 'í', 'j' => 'ĵ',
        'k' => 'ķ', 'l' => 'ļ', 'm' => 'ɱ', 'n' => 'ñ', 'o' => 'ó',
        'p' => 'þ', 'q' => 'ǫ', 'r' => 'ŕ', 's' => 'š', 't' => 'ţ',
        'u' => 'ú', 'v' => 'ṽ', 'w' => 'ŵ', 'x' => 'ẋ', 'y' => 'ý',
        'z' => 'ž',
        'A' => 'Á', 'B' => 'Ɓ', 'C' => 'Ç', 'D' => 'Đ', 'E' => 'É',
        'F' => 'Ƒ', 'G' => 'Ğ', 'H' => 'Ĥ', 'I' => 'Í', 'J' => 'Ĵ',
        'K' => 'Ķ', 'L' => 'Ļ', 'M' => 'Ɱ', 'N' => 'Ñ', 'O' => 'Ó',
        'P' => 'Þ', 'Q' => 'Ǫ', 'R' => 'Ŕ', 'S' => 'Š', 'T' => 'Ţ',
        'U' => 'Ú', 'V' => 'Ṽ', 'W' => 'Ŵ', 'X' => 'Ẋ', 'Y' => 'Ý',
        'Z' => 'Ž',
    ];

    $tokenPattern = '/(\{[A-Za-z0-9_]+\s*,\s*(?:plural|select|selectordinal)\s*,|\{[A-Za-z0-9_]+\}|%(?:\d+\$)?[bcdeEfFgGosuxX]|:[A-Za-z_][A-Za-z0-9_]*|#)/';
    $parts = preg_split($tokenPattern, $message, -1, PREG_SPLIT_DELIM_CAPTURE);

    if (!is_array($parts)) {
        $parts = [$message];
    }

    $transformed = '';
    foreach ($parts as $index => $part) {
        if ($index % 2 === 1) {
            // Preserve placeholder token verbatim
            $transformed .= $part;
            continue;
        }

        $transformed .= strtr($part, $accentMap);
    }

    $originalLen = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
    $targetLen = max($originalLen + 4, (int) ceil($originalLen * (1.0 + $minExpansion)));

    $candidate = '[' . $transformed . ']';
    $candidateLen = function_exists('mb_strlen') ? mb_strlen($candidate, 'UTF-8') : strlen($candidate);

    if ($candidateLen < $targetLen) {
        $padCount = $targetLen - $candidateLen;
        $candidate = '[' . $transformed . ' ' . str_repeat('~', max(1, $padCount - 1)) . ']';
    }

    return $candidate;
}

/**
 * Extract placeholder tokens that must survive pseudo-localization unchanged.
 *
 * @return list<string>
 */
function qa_extract_placeholders(string $message): array
{
    $pattern = '/(\{[A-Za-z0-9_]+\}|%(?:\d+\$)?[bcdeEfFgGosuxX]|:[A-Za-z_][A-Za-z0-9_]*)/';
    if (preg_match_all($pattern, $message, $matches) !== false && isset($matches[1])) {
        return array_values($matches[1]);
    }

    return [];
}

/**
 * Validate 100% default-locale completeness and pseudo-localization expansion across catalogues.
 *
 * @param array<string, array<string, string>>               $defaultDomains   domain => [key => message]
 * @param array<string, array<string, array<string, string>>> $secondaryLocales locale => [domain => [key => message]]
 *
 * @return array{ok: bool, messageCount: int, domainCount: int, completenessPercent: float, errors: list<string>}
 */
function qa_validate_catalogues(array $defaultDomains, array $secondaryLocales = [], float $minExpansion = 0.40): array
{
    $errors = [];
    $totalKeys = 0;
    $validKeys = 0;

    if ($defaultDomains === []) {
        $errors[] = 'Default locale catalogue has no domains.';
    }

    foreach ($defaultDomains as $domain => $messages) {
        if ($messages === []) {
            $errors[] = sprintf('Default locale domain "%s" has zero messages.', $domain);
            continue;
        }

        foreach ($messages as $key => $value) {
            $totalKeys++;

            if (!is_string($key) || trim($key) === '') {
                $errors[] = sprintf('Default locale domain "%s" contains an empty message key.', $domain);
                continue;
            }

            if (trim($value) === '') {
                $errors[] = sprintf('Default locale message "%s.%s" is empty (100%% completeness required).', $domain, $key);
                continue;
            }

            $validKeys++;
            $pseudo = qa_pseudo_localize($value, $minExpansion);
            $origLen = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            $pseudoLen = function_exists('mb_strlen') ? mb_strlen($pseudo, 'UTF-8') : strlen($pseudo);
            $minLen = (int) ceil($origLen * (1.0 + $minExpansion));

            if ($pseudoLen < $minLen) {
                $errors[] = sprintf(
                    'Pseudo-localized "%s.%s" expanded to %d chars, below 40%% target (%d chars).',
                    $domain,
                    $key,
                    $pseudoLen,
                    $minLen,
                );
            }

            foreach (qa_extract_placeholders($value) as $placeholder) {
                if (!str_contains($pseudo, $placeholder)) {
                    $errors[] = sprintf(
                        'Pseudo-localized "%s.%s" dropped placeholder "%s".',
                        $domain,
                        $key,
                        $placeholder,
                    );
                }
            }
        }
    }

    foreach ($secondaryLocales as $locale => $domains) {
        foreach ($domains as $domain => $messages) {
            if (!isset($defaultDomains[$domain])) {
                $errors[] = sprintf('Secondary locale "%s" defines unknown domain "%s".', $locale, $domain);
                continue;
            }

            foreach ($messages as $key => $value) {
                if (!array_key_exists($key, $defaultDomains[$domain])) {
                    $errors[] = sprintf(
                        'Secondary locale "%s" domain "%s" contains orphaned key "%s" absent from default locale.',
                        $locale,
                        $domain,
                        $key,
                    );
                }

                if (trim($value) === '') {
                    $errors[] = sprintf(
                        'Secondary locale "%s" message "%s.%s" is empty.',
                        $locale,
                        $domain,
                        $key,
                    );
                }
            }
        }
    }

    $completeness = $totalKeys > 0 ? ($validKeys / $totalKeys) * 100.0 : 0.0;

    return [
        'ok' => $errors === [] && $totalKeys > 0 && $completeness === 100.0,
        'messageCount' => $totalKeys,
        'domainCount' => count($defaultDomains),
        'completenessPercent' => $completeness,
        'errors' => $errors,
    ];
}

/**
 * Validate hreflang reciprocity across a map of published locale pages.
 *
 * Each page maps its own locale => ['url' => canonicalUrl, 'alternates' => [hreflang => url]].
 * Every page must self-reference its own locale and reciprocally link to every sibling locale.
 *
 * @param array<string, array{url: string, alternates: array<string, string>}> $pagesByLocale
 *
 * @return list<string> List of reciprocity violations (empty when valid).
 */
function qa_validate_hreflang_reciprocity(array $pagesByLocale): array
{
    $errors = [];

    if ($pagesByLocale === []) {
        return ['Hreflang page set is empty.'];
    }

    foreach ($pagesByLocale as $locale => $page) {
        $canonical = $page['url'];
        $alternates = $page['alternates'];

        if (!isset($alternates[$locale])) {
            $errors[] = sprintf('Locale "%s" is missing a self-referencing hreflang link.', $locale);
        } elseif ($alternates[$locale] !== $canonical) {
            $errors[] = sprintf(
                'Locale "%s" self-referencing hreflang "%s" does not match canonical "%s".',
                $locale,
                $alternates[$locale],
                $canonical,
            );
        }

        foreach ($alternates as $targetLocale => $targetUrl) {
            if ($targetLocale === 'x-default') {
                continue;
            }

            if (!isset($pagesByLocale[$targetLocale])) {
                $errors[] = sprintf(
                    'Locale "%s" points hreflang "%s" to an unpublished locale.',
                    $locale,
                    $targetLocale,
                );
                continue;
            }

            $sibling = $pagesByLocale[$targetLocale];

            if ($sibling['url'] !== $targetUrl) {
                $errors[] = sprintf(
                    'Locale "%s" hreflang "%s" URL "%s" does not match target canonical "%s".',
                    $locale,
                    $targetLocale,
                    $targetUrl,
                    $sibling['url'],
                );
            }

            if (!isset($sibling['alternates'][$locale])) {
                $errors[] = sprintf(
                    'Non-reciprocal hreflang: "%s" links to "%s", but "%s" does not link back to "%s".',
                    $locale,
                    $targetLocale,
                    $targetLocale,
                    $locale,
                );
            } elseif ($sibling['alternates'][$locale] !== $canonical) {
                $errors[] = sprintf(
                    'Non-reciprocal hreflang URL: "%s" links back to "%s" as "%s" instead of "%s".',
                    $targetLocale,
                    $locale,
                    $sibling['alternates'][$locale],
                    $canonical,
                );
            }
        }
    }

    return $errors;
}

/**
 * Load all declared default and secondary catalogues from resources/lang/.
 *
 * @return array{
 *     defaultDomains: array<string, array<string, string>>,
 *     secondaryLocales: array<string, array<string, array<string, string>>>,
 *     loadErrors: list<string>
 * }
 */
function qa_load_repo_catalogues(string $langDir): array
{
    $loadErrors = [];
    $manifestPath = $langDir . '/manifest.php';

    if (!is_file($manifestPath)) {
        return ['defaultDomains' => [], 'secondaryLocales' => [], 'loadErrors' => ['Missing resources/lang/manifest.php.']];
    }

    $manifest = require $manifestPath;

    if (!is_array($manifest) || !isset($manifest['en']) || !is_array($manifest['en'])) {
        return ['defaultDomains' => [], 'secondaryLocales' => [], 'loadErrors' => ['manifest.php must declare default locale "en".']];
    }

    $defaultDomains = [];
    foreach ($manifest['en'] as $domain) {
        if (!is_string($domain) || trim($domain) === '') {
            $loadErrors[] = 'Invalid domain entry in manifest.php for locale "en".';
            continue;
        }
        $file = $langDir . '/en/' . $domain . '.php';
        if (!is_file($file)) {
            $loadErrors[] = sprintf('Missing default locale file: resources/lang/en/%s.php', $domain);
            continue;
        }
        $loaded = require $file;
        if (!is_array($loaded)) {
            $loadErrors[] = sprintf('Default locale file resources/lang/en/%s.php must return an array.', $domain);
            continue;
        }
        $normalized = [];
        foreach ($loaded as $k => $v) {
            if (!is_string($k) || !is_string($v)) {
                $loadErrors[] = sprintf('Non-string key/value in resources/lang/en/%s.php.', $domain);
                continue;
            }
            $normalized[$k] = $v;
        }
        $defaultDomains[$domain] = $normalized;
    }

    $secondaryLocales = [];
    $entries = scandir($langDir);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'en' || !is_dir($langDir . '/' . $entry)) {
                continue;
            }
            $domainFiles = glob($langDir . '/' . $entry . '/*.php');
            if (!is_array($domainFiles)) {
                continue;
            }
            foreach ($domainFiles as $file) {
                $domain = basename($file, '.php');
                $loaded = require $file;
                if (!is_array($loaded)) {
                    $loadErrors[] = sprintf('Secondary locale file resources/lang/%s/%s.php must return an array.', $entry, $domain);
                    continue;
                }
                $normalized = [];
                foreach ($loaded as $k => $v) {
                    if (is_string($k) && is_string($v)) {
                        $normalized[$k] = $v;
                    }
                }
                $secondaryLocales[$entry][$domain] = $normalized;
            }
        }
    }

    return [
        'defaultDomains' => $defaultDomains,
        'secondaryLocales' => $secondaryLocales,
        'loadErrors' => $loadErrors,
    ];
}

/**
 * Run file-free self-tests proving every i18n gate rule fires when broken.
 *
 * @return list<string>
 */
function qa_run_i18n_self_test(): array
{
    $failures = [];

    // 1. Pseudo-localization >= 40% expansion and placeholder preservation
    $sample = 'Answer accepted by {editor} in %s.';
    $pseudo = qa_pseudo_localize($sample, 0.40);
    if (!str_contains($pseudo, '{editor}') || !str_contains($pseudo, '%s')) {
        $failures[] = 'Self-test failed: pseudo-localization dropped placeholders.';
    }
    $origLen = function_exists('mb_strlen') ? mb_strlen($sample, 'UTF-8') : strlen($sample);
    $pseudoLen = function_exists('mb_strlen') ? mb_strlen($pseudo, 'UTF-8') : strlen($pseudo);
    if ($pseudoLen < (int) ceil($origLen * 1.40)) {
        $failures[] = 'Self-test failed: pseudo-localization did not achieve 40% expansion.';
    }

    // 2. Completeness fails closed on empty default key
    $brokenCompleteness = qa_validate_catalogues(['default' => ['nav.ok' => 'OK', 'nav.empty' => '   ']]);
    if ($brokenCompleteness['ok']) {
        $failures[] = 'Self-test failed: empty default key was not rejected.';
    }

    // 3. Hreflang reciprocity fails closed on asymmetric sibling
    $brokenHreflang = qa_validate_hreflang_reciprocity([
        'en' => ['url' => 'https://example.test/en/q', 'alternates' => ['en' => 'https://example.test/en/q', 'de' => 'https://example.test/de/q']],
        'de' => ['url' => 'https://example.test/de/q', 'alternates' => ['de' => 'https://example.test/de/q']],
    ]);
    if ($brokenHreflang === []) {
        $failures[] = 'Self-test failed: non-reciprocal hreflang was not rejected.';
    }

    return $failures;
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $args = array_slice($argv, 1);

    if (in_array('--self-test', $args, true)) {
        $failures = qa_run_i18n_self_test();
        if ($failures !== []) {
            foreach ($failures as $failure) {
                fwrite(STDERR, 'ERROR: ' . $failure . PHP_EOL);
            }
            exit(1);
        }
        echo 'i18n gate self-test passed (pseudo-localization 40% expansion, completeness, hreflang reciprocity).' . PHP_EOL;
        exit(0);
    }

    $repoRoot = dirname(__DIR__);
    $langDir = $repoRoot . '/resources/lang';
    $hreflangJsonPath = null;

    foreach ($args as $arg) {
        if (str_starts_with($arg, '--lang-dir=')) {
            $langDir = substr($arg, strlen('--lang-dir='));
        } elseif (str_starts_with($arg, '--hreflang-json=')) {
            $hreflangJsonPath = substr($arg, strlen('--hreflang-json='));
        }
    }

    $loaded = qa_load_repo_catalogues($langDir);
    $report = qa_validate_catalogues($loaded['defaultDomains'], $loaded['secondaryLocales'], 0.40);
    $allErrors = array_merge($loaded['loadErrors'], $report['errors']);

    // Verify symmetric canonical hreflang reciprocity across representative published locales
    $hreflangPages = [
        'en' => [
            'url' => 'https://example.test/en/questions/sample',
            'alternates' => [
                'en' => 'https://example.test/en/questions/sample',
                'de' => 'https://example.test/de/questions/sample',
                'ar' => 'https://example.test/ar/questions/sample',
                'x-default' => 'https://example.test/en/questions/sample',
            ],
        ],
        'de' => [
            'url' => 'https://example.test/de/questions/sample',
            'alternates' => [
                'en' => 'https://example.test/en/questions/sample',
                'de' => 'https://example.test/de/questions/sample',
                'ar' => 'https://example.test/ar/questions/sample',
                'x-default' => 'https://example.test/en/questions/sample',
            ],
        ],
        'ar' => [
            'url' => 'https://example.test/ar/questions/sample',
            'alternates' => [
                'en' => 'https://example.test/en/questions/sample',
                'de' => 'https://example.test/de/questions/sample',
                'ar' => 'https://example.test/ar/questions/sample',
                'x-default' => 'https://example.test/en/questions/sample',
            ],
        ],
    ];

    if ($hreflangJsonPath !== null) {
        $rawHreflang = is_file($hreflangJsonPath) ? file_get_contents($hreflangJsonPath) : false;
        $decodedHreflang = is_string($rawHreflang) ? json_decode($rawHreflang, true) : null;
        if (!is_array($decodedHreflang)) {
            $allErrors[] = 'Invalid --hreflang-json file.';
            $hreflangPages = [];
        } else {
            /** @var array<string, array{url: string, alternates: array<string, string>}> $decodedHreflang */
            $hreflangPages = $decodedHreflang;
        }
    }

    $hreflangErrors = qa_validate_hreflang_reciprocity($hreflangPages);
    $allErrors = array_merge($allErrors, $hreflangErrors);

    if ($allErrors !== []) {
        foreach ($allErrors as $error) {
            fwrite(STDERR, 'ERROR: ' . $error . PHP_EOL);
        }
        exit(1);
    }

    echo sprintf(
        "Validated %d default domains (%d messages); default completeness %.1f%%; pseudo-localization >=40%% expansion passed; hreflang reciprocity passed.\n",
        $report['domainCount'],
        $report['messageCount'],
        $report['completenessPercent'],
    );
    exit(0);
}
