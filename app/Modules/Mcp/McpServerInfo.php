<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

/**
 * Immutable MCP server identity and negotiated capability manifest (MCP-001).
 */
final readonly class McpServerInfo
{
    public function __construct(
        public string $name = 'question-answer-cms',
        public string $version = '0.6.0',
        public bool $supportsTools = true,
        public bool $supportsResources = true,
        public ?string $instructions = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function capabilities(): array
    {
        $caps = [];

        if ($this->supportsTools) {
            $caps['tools'] = ['listChanged' => false];
        }

        if ($this->supportsResources) {
            $caps['resources'] = ['subscribe' => false, 'listChanged' => false];
        }

        return $caps;
    }
}
