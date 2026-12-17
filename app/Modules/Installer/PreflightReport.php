<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Aggregated result of hosting feasibility and private-path preflight checks (INS-001).
 */
final readonly class PreflightReport
{
    /**
     * @param list<PreflightCheckResult> $checks
     */
    public function __construct(
        public array $checks,
    ) {
    }

    public function canInstall(): bool
    {
        return $this->blockingFailures() === [];
    }

    public function hasExposedPrivatePath(): bool
    {
        foreach ($this->checks as $check) {
            if (str_starts_with($check->id, 'private_path_') && $check->status === PreflightCheckResult::STATUS_FAIL) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<PreflightCheckResult>
     */
    public function blockingFailures(): array
    {
        return array_values(array_filter(
            $this->checks,
            static fn (PreflightCheckResult $c): bool => $c->blocking && $c->status === PreflightCheckResult::STATUS_FAIL,
        ));
    }

    /**
     * @return list<PreflightCheckResult>
     */
    public function warnings(): array
    {
        return array_values(array_filter(
            $this->checks,
            static fn (PreflightCheckResult $c): bool => $c->status === PreflightCheckResult::STATUS_WARN,
        ));
    }
}
