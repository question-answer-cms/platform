<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use Closure;

/**
 * `AiProvider` decorator enforcing administrator cost/token caps, timeout ceilings,
 * and prompt PII/secret redaction BEFORE any outbound request is sent (AI-002).
 */
final class BudgetAndPrivacyAiProvider implements AiProvider
{
    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param callable(): int|null $clock
     */
    public function __construct(
        private readonly AiProvider $inner,
        private readonly AiBudgetPolicy $policy,
        private readonly AiUsageLedger $ledger,
        private readonly AiPromptRedactor $redactor = new AiPromptRedactor(),
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function providerId(): string
    {
        return $this->inner->providerId();
    }

    public function isEnabled(): bool
    {
        return $this->inner->isEnabled();
    }

    public function policy(): AiBudgetPolicy
    {
        return $this->policy;
    }

    /**
     * Redact sensitive prompt data, enforce timeout + per-request + monthly caps before
     * calling the inner provider, and record actual usage in the ledger.
     *
     * @throws AiProviderException
     * @throws AiBudgetExceededException
     */
    public function complete(AiCompletionRequest $request): AiCompletionResponse
    {
        if (!$this->inner->isEnabled()) {
            throw AiProviderException::because(
                AiProviderException::REASON_AI_DISABLED,
                'AI provider is disabled.',
            );
        }

        $redacted = $this->redactor->redactRequest(
            $request,
            $this->policy->redactPersonalData,
            $this->policy->redactSecrets,
        );

        $effectiveTimeout = $redacted->timeoutSec !== null
            ? min($redacted->timeoutSec, $this->policy->timeoutSec)
            : $this->policy->timeoutSec;

        $cappedRequest = new AiCompletionRequest(
            messages: $redacted->messages,
            model: $redacted->model,
            maxTokens: $redacted->maxTokens,
            temperature: $redacted->temperature,
            locale: $redacted->locale,
            timeoutSec: $effectiveTimeout,
        );

        $estimatedPromptTokens = $this->policy->estimatePromptTokens($cappedRequest);
        $estimatedTotalTokens = $estimatedPromptTokens + $cappedRequest->maxTokens;

        if ($estimatedTotalTokens > $this->policy->maxTokensPerRequest) {
            throw AiBudgetExceededException::because(
                AiBudgetExceededException::REASON_REQUEST_TOKEN_CAP,
                sprintf(
                    'Estimated request tokens (%d) exceed per-request cap (%d).',
                    $estimatedTotalTokens,
                    $this->policy->maxTokensPerRequest,
                ),
            );
        }

        $estimatedCostMicroUsd = $this->policy->estimateCostMicroUsd($estimatedPromptTokens, $cappedRequest->maxTokens);

        if ($estimatedCostMicroUsd > $this->policy->maxRequestCostMicroUsd) {
            throw AiBudgetExceededException::because(
                AiBudgetExceededException::REASON_REQUEST_COST_CAP,
                sprintf(
                    'Estimated request cost (%d micro-USD) exceeds per-request cap (%d micro-USD).',
                    $estimatedCostMicroUsd,
                    $this->policy->maxRequestCostMicroUsd,
                ),
            );
        }

        $yearMonth = gmdate('Y-m', ($this->clock)());
        $currentMonthlyTokens = $this->ledger->monthlyTokens($yearMonth);

        if (($currentMonthlyTokens + $estimatedTotalTokens) > $this->policy->maxMonthlyTokens) {
            throw AiBudgetExceededException::because(
                AiBudgetExceededException::REASON_MONTHLY_TOKEN_CAP,
                sprintf(
                    'Monthly token budget (%d) would be exceeded (used: %d, requested: %d).',
                    $this->policy->maxMonthlyTokens,
                    $currentMonthlyTokens,
                    $estimatedTotalTokens,
                ),
            );
        }

        $currentMonthlyCost = $this->ledger->monthlyCostMicroUsd($yearMonth);

        if (($currentMonthlyCost + $estimatedCostMicroUsd) > $this->policy->maxMonthlyCostMicroUsd) {
            throw AiBudgetExceededException::because(
                AiBudgetExceededException::REASON_MONTHLY_COST_CAP,
                sprintf(
                    'Monthly cost budget (%d micro-USD) would be exceeded (used: %d, requested: %d).',
                    $this->policy->maxMonthlyCostMicroUsd,
                    $currentMonthlyCost,
                    $estimatedCostMicroUsd,
                ),
            );
        }

        $response = $this->inner->complete($cappedRequest);

        $actualPromptTokens = $response->usage->promptTokens > 0
            ? $response->usage->promptTokens
            : $estimatedPromptTokens;
        $actualCompletionTokens = $response->usage->completionTokens;
        $actualTotalTokens = $response->usage->totalTokens > 0
            ? $response->usage->totalTokens
            : ($actualPromptTokens + $actualCompletionTokens);
        $actualCostMicroUsd = $this->policy->estimateCostMicroUsd($actualPromptTokens, $actualCompletionTokens);

        $this->ledger->record($yearMonth, $actualTotalTokens, $actualCostMicroUsd);

        return $response;
    }
}
