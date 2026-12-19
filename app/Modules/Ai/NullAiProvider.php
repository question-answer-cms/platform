<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Default no-op AI provider used when no provider is configured or AI is disabled (AI-001).
 *
 * Guarantees zero AI execution and zero outbound network requests on baseline installations.
 */
final class NullAiProvider implements AiProvider
{
    public function providerId(): string
    {
        return 'none';
    }

    public function isEnabled(): bool
    {
        return false;
    }

    public function complete(AiCompletionRequest $request): AiCompletionResponse
    {
        throw AiProviderException::because(
            AiProviderException::REASON_AI_DISABLED,
            'AI features are disabled because no provider is configured and enabled.',
        );
    }
}
