<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Http\Response;

/**
 * Renders the HTML installer preflight page with fail-closed blocking status (INS-001).
 */
final class PreflightPageRenderer
{
    public function render(PreflightReport $report): Response
    {
        $canInstall = $report->canInstall();
        $banner = $canInstall
            ? 'All required hosting and private-path checks passed. You may continue installation.'
            : 'Installation is blocked until every failing check below is resolved.';

        $rows = [];

        foreach ($report->checks as $check) {
            $remediationHtml = $check->remediation !== null
                ? '<p>' . $this->escape($check->remediation) . '</p>'
                : '';

            $rows[] = sprintf(
                '<tr data-check-id="%s" data-status="%s"><td>%s</td><td>%s</td><td>%s%s</td></tr>',
                $this->escape($check->id),
                $this->escape($check->status),
                $this->escape($check->label),
                $this->escape(strtoupper($check->status)),
                $this->escape($check->detail),
                $remediationHtml,
            );
        }

        $html = "<!doctype html>\n"
            . "<html lang=\"en\">\n"
            . "<head><meta charset=\"utf-8\"><title>Installation Preflight</title></head>\n"
            . "<body>\n"
            . "<main>\n"
            . "<h1>Installation Preflight</h1>\n"
            . '<p role="status">' . $this->escape($banner) . "</p>\n"
            . "<table>\n"
            . "<thead><tr><th>Check</th><th>Status</th><th>Details &amp; Remediation</th></tr></thead>\n"
            . "<tbody>\n"
            . implode("\n", $rows) . "\n"
            . "</tbody>\n"
            . "</table>\n"
            . "</main>\n"
            . "</body>\n"
            . "</html>\n";

        return new Response(
            status: $canInstall ? 200 : 503,
            body: $html,
            headers: [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
