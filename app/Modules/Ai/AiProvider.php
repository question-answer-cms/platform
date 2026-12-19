<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Provider-independent AI completion contract (AI-001).
 *
 * All AI capabilities are strictly opt-in and off by default.
 */
interface AiProvider
{
    public function providerId(): string;

    public function isEnabled(): bool;

    /**
     * Execute a completion request against the configured provider.
     *
     * @throws AiProviderException When AI is disabled, misconfigured, or the call fails.
     */
    public function complete(AiCompletionRequest $request): AiCompletionResponse;
}
