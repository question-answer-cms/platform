<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * CLI runner backing `bin/qa doctor` (INS-001).
 */
final class DoctorCommand
{
    public function __construct(
        private readonly HostingPreflightChecker $checker = new HostingPreflightChecker(),
    ) {
    }

    /**
     * Run all preflight checks and return [exitCode, formattedOutput].
     *
     * @param list<string> $args CLI arguments after `doctor` (supports `--url=https://...`).
     *
     * @return array{exitCode: int, output: string}
     */
    public function run(string $storagePath, array $args = []): array
    {
        $baseUrl = null;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--url=')) {
                $baseUrl = substr($arg, 6);
            }
        }

        $report = $this->checker->check($storagePath, $baseUrl);
        $lines = ['QuestionAnswer Host Doctor (INS-001)'];

        foreach ($report->checks as $check) {
            $tag = strtoupper($check->status);
            $lines[] = sprintf('[%s] %s: %s', $tag, $check->label, $check->detail);

            if ($check->remediation !== null) {
                $lines[] = '       Fix: ' . $check->remediation;
            }
        }

        if ($report->canInstall()) {
            $lines[] = 'Result: READY (all blocking checks passed).';

            return ['exitCode' => 0, 'output' => implode("\n", $lines) . "\n"];
        }

        $lines[] = sprintf(
            'Result: BLOCKED (%d blocking failure(s) must be fixed before installation).',
            count($report->blockingFailures()),
        );

        return ['exitCode' => 1, 'output' => implode("\n", $lines) . "\n"];
    }
}
