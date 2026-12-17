<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use RuntimeException;

/**
 * Thrown by ExtensionCostGate when an extension exceeds its query, render, or artifact budget (PERF-008).
 */
final class CostBudgetExceeded extends RuntimeException
{
    public function __construct(
        public readonly ExtensionCostReport $report,
    ) {
        parent::__construct(sprintf(
            'Extension "%s" exceeded cost budget: %s',
            $report->extensionId,
            implode('; ', $report->violations)
        ));
    }
}
