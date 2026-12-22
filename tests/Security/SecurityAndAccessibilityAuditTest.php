<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Security;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Automated v1.0 Security & WCAG 2.2 AA Accessibility Audit gate (REL-002, SEC-J-01).
 *
 * Verifies:
 * 1. Every SEC-* ID in docs/SECURITY_REQUIREMENTS.md is recorded in
 *    docs/SECURITY_AND_ACCESSIBILITY_AUDIT.md with status PASS and a real, existing
 *    PHPUnit negative test file on disk.
 * 2. Zero open Critical or High security or accessibility findings exist.
 * 3. Supply-chain & repository security controls (SEC-H-01..05, SEC-J-02..04) hold.
 * 4. Canonical HTML fixtures satisfy WCAG 2.2 AA structural & CSP invariants.
 * 5. Fail-closed negative tests (SEC-J-01) prove the audit validators reject gaps,
 *    open High/Critical findings, and inaccessible HTML fixtures.
 */
#[Group('security')]
#[Group('release')]
final class SecurityAndAccessibilityAuditTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testEverySecurityRequirementHasRecordedAuditAndExistingNegativeTestFile(): void
    {
        $requirementsMd = (string) file_get_contents($this->root . '/docs/SECURITY_REQUIREMENTS.md');
        $auditMd = (string) file_get_contents($this->root . '/docs/SECURITY_AND_ACCESSIBILITY_AUDIT.md');

        $requiredIds = $this->extractSecIds($requirementsMd);
        self::assertGreaterThanOrEqual(45, count($requiredIds), 'Expected full SEC-* catalog in SECURITY_REQUIREMENTS.md.');

        $result = $this->validateSecurityAuditDocument($requiredIds, $auditMd, $this->root);

        self::assertSame([], $result['missingIds'], 'Missing SEC-* IDs in audit report.');
        self::assertSame([], $result['missingFiles'], 'Referenced negative test files missing on disk.');
        self::assertSame([], $result['nonPassingIds'], 'All SEC-* controls must have status PASS.');
        self::assertFalse($result['hasOpenHighOrCritical'], 'Release audit must have zero open High or Critical findings.');
    }

    public function testAuditValidatorFailsClosedOnMissingSecIdOrOpenHighFinding(): void
    {
        $incompleteAudit = <<<'MD'
| Severity | Security findings (open) | Accessibility findings (open) | Release gate status |
| --- | --- | --- | --- |
| Critical | 0 | 0 | PASS |
| High | 1 | 0 | FAIL |

| ID | Gate | Named negative test file | Fail-closed negative test evidence | Status |
| --- | --- | --- | --- | --- |
| SEC-A-01 | Merge | `tests/Unit/Core/Security/DoesNotExistTest.php` | Fake | FAIL |
MD;

        $result = $this->validateSecurityAuditDocument(['SEC-A-01', 'SEC-A-02'], $incompleteAudit, $this->root);

        self::assertContains('SEC-A-02', $result['missingIds'], 'Missing SEC ID must fail closed.');
        self::assertContains('tests/Unit/Core/Security/DoesNotExistTest.php', $result['missingFiles'], 'Non-existent test file must fail closed.');
        self::assertContains('SEC-A-01', $result['nonPassingIds'], 'Non-PASS status must fail closed.');
        self::assertTrue($result['hasOpenHighOrCritical'], 'Open High finding must fail closed.');
    }

    public function testSupplyChainAndRepositorySecurityControlsHold(): void
    {
        // SEC-H-01 & SEC-H-02: every remote action in .github/workflows/*.yml pinned to 40-char SHA & contents: read
        $workflows = glob($this->root . '/.github/workflows/*.yml');
        self::assertIsArray($workflows);
        self::assertNotEmpty($workflows);

        foreach ($workflows as $workflowPath) {
            $content = (string) file_get_contents($workflowPath);
            self::assertStringContainsString('contents: read', $content, basename($workflowPath) . ' must declare least-privilege contents: read.');

            preg_match_all('/^\s*(?:-\s+)?uses:\s*(\S+)/m', $content, $matches);
            foreach ($matches[1] as $actionRef) {
                if (str_starts_with($actionRef, './') || str_starts_with($actionRef, 'docker://')) {
                    continue;
                }
                self::assertMatchesRegularExpression(
                    '/^[^@]+@[0-9a-f]{40}$/',
                    $actionRef,
                    'SEC-H-01: unpinned action in ' . basename($workflowPath) . ': ' . $actionRef,
                );
            }
        }

        // SEC-H-03: CODEOWNERS governs .github/
        $codeownersPath = $this->root . '/.github/CODEOWNERS';
        self::assertFileExists($codeownersPath);
        self::assertStringContainsString('.github/', (string) file_get_contents($codeownersPath));

        // SEC-H-05 & SEC-J-04: SECURITY.md private vulnerability reporting
        $securityPolicyPath = $this->root . '/SECURITY.md';
        self::assertFileExists($securityPolicyPath);
        self::assertNotSame('', trim((string) file_get_contents($securityPolicyPath)));

        // SEC-J-02: PR template requires security impact / threat-model check
        $prTemplatePath = $this->root . '/.github/pull_request_template.md';
        self::assertFileExists($prTemplatePath);
        self::assertStringContainsString('Security', (string) file_get_contents($prTemplatePath));
    }

    public function testCanonicalHtmlFixturesSatisfyWcag22AaAndCspInvariants(): void
    {
        $fixtures = [
            $this->root . '/tests/Fixtures/visual-baselines/feed.html',
            $this->root . '/tests/Fixtures/visual-baselines/question-page.html',
            $this->root . '/tests/Fixtures/visual-baselines/admin-shell.html',
        ];

        foreach ($fixtures as $fixturePath) {
            self::assertFileExists($fixturePath);
            $html = (string) file_get_contents($fixturePath);
            $violations = $this->auditHtmlForWcag22Aa($html);

            self::assertSame(
                [],
                $violations,
                'WCAG 2.2 AA violations in ' . basename($fixturePath) . ': ' . implode('; ', $violations),
            );
        }

        // Verify audit document records both axe-core and manual keyboard + screen-reader checks.
        $auditMd = (string) file_get_contents($this->root . '/docs/SECURITY_AND_ACCESSIBILITY_AUDIT.md');
        self::assertStringContainsString('axe-core', $auditMd);
        self::assertStringContainsString('Manual keyboard-only navigation checklist', $auditMd);
        self::assertStringContainsString('Manual screen-reader checklist', $auditMd);
    }

    public function testWcagAuditFailsClosedOnInaccessibleMarkupAndInlineScripts(): void
    {
        $badHtml = <<<'HTML'
<!doctype html>
<html>
<head><meta charset="utf-8"><title></title></head>
<body>
<main id="main-content">
<h1>Title</h1>
<h3>Skipped h2</h3>
<img src="/a.png">
<input type="text" id="orphan" name="q">
<button type="button" tabindex="3" onclick="alert(1)"></button>
<script>console.log('inline')</script>
</main>
</body>
</html>
HTML;

        $violations = $this->auditHtmlForWcag22Aa($badHtml);

        self::assertContains('WCAG 3.1.1: <html> must declare a non-empty lang attribute.', $violations);
        self::assertContains('WCAG 2.4.2: <title> must be present and non-empty.', $violations);
        self::assertContains('WCAG 2.4.1: skip link to #main-content is missing.', $violations);
        self::assertContains('WCAG 1.3.1: skipped heading level from h1 to h3.', $violations);
        self::assertContains('WCAG 1.1.1: <img> element is missing alt attribute.', $violations);
        self::assertContains('WCAG 1.3.1: form control missing accessible label (input#orphan).', $violations);
        self::assertContains('WCAG 4.1.2: <button> is missing an accessible name.', $violations);
        self::assertContains('WCAG 2.4.3: positive tabindex="3" breaks natural focus order.', $violations);
        self::assertContains('SEC-C-03: inline <script> element is forbidden by CSP.', $violations);
        self::assertContains('SEC-C-03: inline event handler attribute "onclick" is forbidden by CSP.', $violations);
    }

    /**
     * @return list<string>
     */
    private function extractSecIds(string $markdown): array
    {
        preg_match_all('/^\|\s*(SEC-[A-J]-\d{2})\s*\|/m', $markdown, $matches);
        $unique = array_values(array_unique($matches[1]));
        sort($unique);

        return $unique;
    }

    /**
     * @param list<string> $requiredIds
     *
     * @return array{
     *     missingIds: list<string>,
     *     missingFiles: list<string>,
     *     nonPassingIds: list<string>,
     *     hasOpenHighOrCritical: bool
     * }
     */
    private function validateSecurityAuditDocument(array $requiredIds, string $auditMd, string $root): array
    {
        $recorded = [];
        $missingFiles = [];
        $nonPassingIds = [];

        preg_match_all(
            '/^\|\s*(SEC-[A-J]-\d{2})\s*\|\s*[^|]+\|\s*`([^`]+)`\s*\|\s*[^|]+\|\s*([A-Z]+)\s*\|/m',
            $auditMd,
            $rows,
            PREG_SET_ORDER,
        );

        foreach ($rows as $row) {
            $id = $row[1];
            $testFile = $row[2];
            $status = $row[3];
            $recorded[$id] = true;

            if ($status !== 'PASS') {
                $nonPassingIds[] = $id;
            }

            $absPath = $root . '/' . ltrim($testFile, '/');
            if (!is_file($absPath)) {
                $missingFiles[] = $testFile;
            } else {
                $source = (string) file_get_contents($absPath);
                if (preg_match('/function\s+test[A-Za-z0-9_]+\s*\(/', $source) !== 1) {
                    $missingFiles[] = $testFile . ' (no test* method)';
                }
            }
        }

        $missingIds = [];
        foreach ($requiredIds as $id) {
            if (!isset($recorded[$id])) {
                $missingIds[] = $id;
            }
        }

        $hasOpenHighOrCritical = false;
        if (preg_match('/^\|\s*Critical\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|/mi', $auditMd, $crit) === 1) {
            if ((int) $crit[1] > 0 || (int) $crit[2] > 0) {
                $hasOpenHighOrCritical = true;
            }
        } else {
            $hasOpenHighOrCritical = true;
        }

        if (preg_match('/^\|\s*High\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|/mi', $auditMd, $high) === 1) {
            if ((int) $high[1] > 0 || (int) $high[2] > 0) {
                $hasOpenHighOrCritical = true;
            }
        } else {
            $hasOpenHighOrCritical = true;
        }

        return [
            'missingIds' => $missingIds,
            'missingFiles' => array_values(array_unique($missingFiles)),
            'nonPassingIds' => array_values(array_unique($nonPassingIds)),
            'hasOpenHighOrCritical' => $hasOpenHighOrCritical,
        ];
    }

    /**
     * @return list<string>
     */
    private function auditHtmlForWcag22Aa(string $html): array
    {
        $violations = [];
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $xpath = new DOMXPath($dom);

        // 3.1.1 Language of Page
        $htmlNodes = $xpath->query('//html');
        $htmlEl = $htmlNodes !== false ? $htmlNodes->item(0) : null;
        if (!$htmlEl instanceof DOMElement || trim($htmlEl->getAttribute('lang')) === '') {
            $violations[] = 'WCAG 3.1.1: <html> must declare a non-empty lang attribute.';
        }

        // 2.4.2 Page Titled
        $titleNodes = $xpath->query('//head/title');
        $titleEl = $titleNodes !== false ? $titleNodes->item(0) : null;
        if (!$titleEl instanceof DOMElement || trim($titleEl->textContent) === '') {
            $violations[] = 'WCAG 2.4.2: <title> must be present and non-empty.';
        }

        // 2.4.1 Bypass Blocks (skip link + main landmark)
        $skipLinks = $xpath->query('//a[@href="#main-content"]');
        if ($skipLinks === false || $skipLinks->length === 0) {
            $violations[] = 'WCAG 2.4.1: skip link to #main-content is missing.';
        }
        $mainNodes = $xpath->query('//main[@id="main-content"]');
        if ($mainNodes === false || $mainNodes->length !== 1) {
            $violations[] = 'WCAG 1.3.1: exactly one <main id="main-content"> landmark is required.';
        }

        // 1.3.1 / 2.4.6 Headings: exactly one h1, no skipped levels
        $h1Nodes = $xpath->query('//h1');
        if ($h1Nodes === false || $h1Nodes->length !== 1) {
            $violations[] = 'WCAG 1.3.1: page must contain exactly one <h1>.';
        }

        $headings = $xpath->query('//h1|//h2|//h3|//h4|//h5|//h6');
        $prevLevel = 0;
        if ($headings !== false) {
            foreach ($headings as $heading) {
                if (!$heading instanceof DOMElement) {
                    continue;
                }
                $level = (int) substr(strtolower($heading->tagName), 1);
                if ($prevLevel > 0 && $level > $prevLevel + 1) {
                    $violations[] = sprintf('WCAG 1.3.1: skipped heading level from h%d to h%d.', $prevLevel, $level);
                }
                $prevLevel = $level;
            }
        }

        // 1.1.1 Images must have alt
        $images = $xpath->query('//img');
        if ($images !== false) {
            foreach ($images as $img) {
                if ($img instanceof DOMElement && !$img->hasAttribute('alt')) {
                    $violations[] = 'WCAG 1.1.1: <img> element is missing alt attribute.';
                }
            }
        }

        // 1.3.1 / 3.3.2 Form controls must have accessible labels
        $labels = [];
        $labelNodes = $xpath->query('//label[@for]');
        if ($labelNodes !== false) {
            foreach ($labelNodes as $label) {
                if ($label instanceof DOMElement && trim($label->textContent) !== '') {
                    $labels[$label->getAttribute('for')] = true;
                }
            }
        }

        $controls = $xpath->query('//input|//textarea|//select');
        if ($controls !== false) {
            foreach ($controls as $control) {
                if (!$control instanceof DOMElement) {
                    continue;
                }
                $type = strtolower($control->getAttribute('type'));
                if ($control->tagName === 'input' && in_array($type, ['hidden', 'submit', 'reset', 'button'], true)) {
                    continue;
                }
                $id = $control->getAttribute('id');
                $hasLabel = ($id !== '' && isset($labels[$id]))
                    || trim($control->getAttribute('aria-label')) !== ''
                    || trim($control->getAttribute('aria-labelledby')) !== '';
                if (!$hasLabel) {
                    $violations[] = sprintf(
                        'WCAG 1.3.1: form control missing accessible label (%s#%s).',
                        $control->tagName,
                        $id,
                    );
                }
            }
        }

        // 4.1.2 Buttons must have accessible names
        $buttons = $xpath->query('//button');
        if ($buttons !== false) {
            foreach ($buttons as $button) {
                if (!$button instanceof DOMElement) {
                    continue;
                }
                $name = trim($button->textContent) !== ''
                    || trim($button->getAttribute('aria-label')) !== ''
                    || trim($button->getAttribute('aria-labelledby')) !== '';
                if (!$name) {
                    $violations[] = 'WCAG 4.1.2: <button> is missing an accessible name.';
                }
            }
        }

        // 2.4.3 Zero positive tabindex
        $tabIndexes = $xpath->query('//*[@tabindex]');
        if ($tabIndexes !== false) {
            foreach ($tabIndexes as $node) {
                if ($node instanceof DOMElement && (int) $node->getAttribute('tabindex') > 0) {
                    $violations[] = sprintf(
                        'WCAG 2.4.3: positive tabindex="%s" breaks natural focus order.',
                        $node->getAttribute('tabindex'),
                    );
                }
            }
        }

        // SEC-C-03: Zero inline scripts or on* event handlers
        $scripts = $xpath->query('//script[not(@src)]');
        if ($scripts !== false && $scripts->length > 0) {
            $violations[] = 'SEC-C-03: inline <script> element is forbidden by CSP.';
        }

        $allElements = $xpath->query('//*');
        if ($allElements !== false) {
            foreach ($allElements as $el) {
                if (!$el instanceof DOMElement || !$el->hasAttributes()) {
                    continue;
                }
                foreach ($el->attributes as $attr) {
                    if (str_starts_with(strtolower($attr->name), 'on')) {
                        $violations[] = sprintf(
                            'SEC-C-03: inline event handler attribute "%s" is forbidden by CSP.',
                            $attr->name,
                        );
                    }
                }
            }
        }

        return array_values(array_unique($violations));
    }
}
