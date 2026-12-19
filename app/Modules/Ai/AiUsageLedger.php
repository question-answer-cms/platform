<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Monthly AI token and cost usage accounting store (AI-002).
 */
interface AiUsageLedger
{
    /**
     * Total tokens recorded for the given UTC `YYYY-MM` period.
     */
    public function monthlyTokens(string $yearMonth): int;

    /**
     * Total cost in micro-USD recorded for the given UTC `YYYY-MM` period.
     */
    public function monthlyCostMicroUsd(string $yearMonth): int;

    /**
     * Add actual completed usage to the given UTC `YYYY-MM` period.
     */
    public function record(string $yearMonth, int $tokens, int $costMicroUsd): void;
}
