<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Immutable summary of an MCP specification conformance suite run (MCP-006).
 */
final readonly class McpConformanceReport
{
    /**
     * @param list<McpConformanceResult> $results
     */
    public function __construct(
        public string $specVersion,
        public array $results,
    ) {
    }

    public function allPassed(): bool
    {
        foreach ($this->results as $result) {
            if (!$result->passed) {
                return false;
            }
        }

        return $this->results !== [];
    }

    /**
     * @return list<McpConformanceResult>
     */
    public function failedResults(): array
    {
        return array_values(array_filter(
            $this->results,
            static fn (McpConformanceResult $r): bool => !$r->passed,
        ));
    }

    public function passedCount(): int
    {
        return count(array_filter(
            $this->results,
            static fn (McpConformanceResult $r): bool => $r->passed,
        ));
    }

    public function totalCount(): int
    {
        return count($this->results);
    }
}
