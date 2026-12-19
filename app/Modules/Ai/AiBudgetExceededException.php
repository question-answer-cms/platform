<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use RuntimeException;

/**
 * Fail-closed exception thrown before an outbound AI call when a token cap, cost cap,
 * or data-privacy policy would be violated (AI-002).
 */
final class AiBudgetExceededException extends RuntimeException
{
    public const REASON_REQUEST_TOKEN_CAP = 'request_token_cap';
    public const REASON_REQUEST_COST_CAP = 'request_cost_cap';
    public const REASON_MONTHLY_TOKEN_CAP = 'monthly_token_cap';
    public const REASON_MONTHLY_COST_CAP = 'monthly_cost_cap';
    public const REASON_DATA_POLICY_DENIED = 'data_policy_denied';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('AI budget/policy refused request [%s]: %s', $reasonCode, $detail));
    }
}
