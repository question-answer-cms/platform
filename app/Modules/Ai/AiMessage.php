<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable chat message sent to an AI provider (AI-001).
 */
final readonly class AiMessage
{
    public const ROLE_SYSTEM = 'system';
    public const ROLE_USER = 'user';
    public const ROLE_ASSISTANT = 'assistant';

    public const ALLOWED_ROLES = [
        self::ROLE_SYSTEM,
        self::ROLE_USER,
        self::ROLE_ASSISTANT,
    ];

    public function __construct(
        public string $role,
        public string $content,
    ) {
        if (!in_array($this->role, self::ALLOWED_ROLES, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported AI message role "%s".', $this->role));
        }

        if (trim($this->content) === '') {
            throw new InvalidArgumentException('AI message content must not be empty.');
        }
    }

    /**
     * @return array{role: string, content: string}
     */
    public function toArray(): array
    {
        return [
            'role' => $this->role,
            'content' => $this->content,
        ];
    }
}
