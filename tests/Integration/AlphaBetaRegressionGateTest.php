<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Enforces v1.0 alpha/beta feedback triage, regression-test coverage, and waiver
 * governance (REL-004, SEC-J-01).
 */
#[Group('release')]
final class AlphaBetaRegressionGateTest extends TestCase
{
    private const RELEASE_AUDIT_DATE = '2026-12-22';

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testFeedbackIssueTemplateExistsAndCapturesRequiredTriageFields(): void
    {
        $templatePath = $this->root . '/.github/ISSUE_TEMPLATE/alpha-beta-feedback.yml';
        self::assertFileExists($templatePath);

        $yaml = (string) file_get_contents($templatePath);
        self::assertStringContainsString('v1.0.0-alpha.1', $yaml);
        self::assertStringContainsString('v1.0.0-beta.1', $yaml);
        self::assertStringContainsString('Hosting environment', $yaml);
        self::assertStringContainsString('Steps to reproduce', $yaml);
    }

    public function testAlphaBetaTriageRegisterHasTestsForEveryFixAndValidOwnersExpiriesForEveryWaiver(): void
    {
        $docPath = $this->root . '/docs/ALPHA_BETA_TRIAGE.md';
        self::assertFileExists($docPath);

        $markdown = (string) file_get_contents($docPath);
        $errors = $this->validateTriageDocument($markdown, $this->root, self::RELEASE_AUDIT_DATE);

        self::assertSame([], $errors, 'Alpha/beta triage gate failed: ' . implode('; ', $errors));
    }

    public function testTriageGateFailsClosedOnUntestedFixOpenRegressionOrExpiredWaiver(): void
    {
        $badDoc = <<<'MD'
# Bad Triage
| `v1.0.0-alpha.1` | ... |
| `v1.0.0-beta.1` | ... |

| ID | Build | Summary | Resolution | Regression test file | Ref |
| --- | --- | --- | --- | --- | --- |
| REG-101 | `v1.0.0-alpha.1` | Missing test file | fixed | `tests/Unit/DoesNotExistTest.php` | PR #1 |
| REG-102 | `v1.0.0-beta.1` | Left open | open | `none` | #2 |
| REG-103 | `v1.0.0-beta.1` | Unknown waiver | waived | `WVR-999` | #3 |

| Waiver ID | Scope | Reason | Owner | Expiry | Status |
| --- | --- | --- | --- | --- | --- |
| WVR-001 | Expired waiver | Old reason | Maintainer | 2026-01-01 | active |
| WVR-002 | Missing owner | Some reason |  | 2027-03-31 | active |
MD;

        $errors = $this->validateTriageDocument($badDoc, $this->root, self::RELEASE_AUDIT_DATE);

        self::assertContains('REG-101: referenced regression test file missing on disk (tests/Unit/DoesNotExistTest.php).', $errors);
        self::assertContains('REG-102: unresolved regression must be fixed with a test or waived (got "open").', $errors);
        self::assertContains('REG-103: references unknown waiver "WVR-999".', $errors);
        self::assertContains('WVR-001: waiver expiry 2026-01-01 is expired relative to 2026-12-22.', $errors);
        self::assertContains('WVR-002: waiver must declare a non-empty owner.', $errors);
    }

    /**
     * @return list<string>
     */
    private function validateTriageDocument(string $markdown, string $root, string $auditDate): array
    {
        $errors = [];

        if (!str_contains($markdown, 'v1.0.0-alpha.1')) {
            $errors[] = 'Triage document must record alpha build (v1.0.0-alpha.1).';
        }
        if (!str_contains($markdown, 'v1.0.0-beta.1')) {
            $errors[] = 'Triage document must record beta build (v1.0.0-beta.1).';
        }

        // Parse waivers first so regressions referencing WVR-* can be validated.
        $waivers = [];
        preg_match_all(
            '/^\|\s*(WVR-\d{3})\s*\|\s*([^|]*)\|\s*([^|]*)\|\s*([^|]*)\|\s*([^|]*)\|\s*([^|]*)\|/m',
            $markdown,
            $waiverRows,
            PREG_SET_ORDER,
        );

        foreach ($waiverRows as $row) {
            $id = trim($row[1]);
            $reason = trim($row[3]);
            $owner = trim($row[4]);
            $expiry = trim($row[5]);
            $waivers[$id] = true;

            if ($reason === '') {
                $errors[] = $id . ': waiver must declare a non-empty reason.';
            }
            if ($owner === '') {
                $errors[] = $id . ': waiver must declare a non-empty owner.';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry) !== 1) {
                $errors[] = $id . ': waiver expiry must be YYYY-MM-DD (got "' . $expiry . '").';
            } elseif ($expiry < $auditDate) {
                $errors[] = sprintf('%s: waiver expiry %s is expired relative to %s.', $id, $expiry, $auditDate);
            }
        }

        // Parse regressions and enforce fix+test or valid waiver.
        preg_match_all(
            '/^\|\s*(REG-\d{3})\s*\|\s*[^|]+\|\s*[^|]+\|\s*([a-z]+)\s*\|\s*`([^`]+)`\s*\|/m',
            $markdown,
            $regRows,
            PREG_SET_ORDER,
        );

        if ($regRows === []) {
            $errors[] = 'Triage document must record at least one triaged regression row (REG-*).';
        }

        foreach ($regRows as $row) {
            $id = trim($row[1]);
            $resolution = trim($row[2]);
            $evidence = trim($row[3]);

            if ($resolution === 'fixed') {
                $abs = $root . '/' . ltrim($evidence, '/');
                if (!is_file($abs)) {
                    $errors[] = sprintf('%s: referenced regression test file missing on disk (%s).', $id, $evidence);
                } else {
                    $src = (string) file_get_contents($abs);
                    if (preg_match('/function\s+test[A-Za-z0-9_]+\s*\(/', $src) !== 1) {
                        $errors[] = sprintf('%s: regression test file has no test* method (%s).', $id, $evidence);
                    }
                }
            } elseif ($resolution === 'waived') {
                if (!isset($waivers[$evidence])) {
                    $errors[] = sprintf('%s: references unknown waiver "%s".', $id, $evidence);
                }
            } else {
                $errors[] = sprintf('%s: unresolved regression must be fixed with a test or waived (got "%s").', $id, $resolution);
            }
        }

        return $errors;
    }
}
