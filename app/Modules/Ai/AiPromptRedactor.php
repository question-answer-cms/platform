<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Redacts personal data and secrets from AI prompts before any outbound call (AI-002, SEC-E-03).
 */
final class AiPromptRedactor
{
    /**
     * Scrub secrets and/or personal data from all messages in a completion request.
     */
    public function redactRequest(
        AiCompletionRequest $request,
        bool $redactPersonalData = true,
        bool $redactSecrets = true,
    ): AiCompletionRequest {
        if (!$redactPersonalData && !$redactSecrets) {
            return $request;
        }

        $redactedMessages = [];

        foreach ($request->messages as $message) {
            $cleaned = $this->redactText($message->content, $redactPersonalData, $redactSecrets);
            $redactedMessages[] = new AiMessage(
                $message->role,
                trim($cleaned) !== '' ? $cleaned : '[REDACTED]',
            );
        }

        return new AiCompletionRequest(
            messages: $redactedMessages,
            model: $request->model,
            maxTokens: $request->maxTokens,
            temperature: $request->temperature,
            locale: $request->locale,
            timeoutSec: $request->timeoutSec,
        );
    }

    /**
     * Scrub secrets and/or personal data from free-form text.
     */
    public function redactText(
        string $text,
        bool $redactPersonalData = true,
        bool $redactSecrets = true,
    ): string {
        $result = $text;

        if ($redactSecrets) {
            // PEM private key blocks.
            $result = $this->replacePattern(
                '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/s',
                '[REDACTED_PEM]',
                $result,
            );

            // Authorization Bearer tokens.
            $result = $this->replacePattern(
                '/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i',
                'Bearer [REDACTED_SECRET]',
                $result,
            );

            // Known provider/platform token prefixes and base64 app keys.
            $result = $this->replacePattern(
                '/\b(?:sk-[A-Za-z0-9_-]{12,}|gh[pousr]_[A-Za-z0-9]{16,}|AKIA[0-9A-Z]{16}|base64:[A-Za-z0-9+\/]{16,}={0,2})\b/',
                '[REDACTED_SECRET]',
                $result,
            );

            // Key-value assignments for passwords, secrets, tokens, or API keys.
            $result = $this->replacePattern(
                '/\b(password|passwd|secret|api[_-]?key|access[_-]?token|auth[_-]?token|db_pass)\s*([=:])\s*([^\s,;]+)/i',
                '$1$2[REDACTED_SECRET]',
                $result,
            );
        }

        if ($redactPersonalData) {
            // Email addresses.
            $result = $this->replacePattern(
                '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/',
                '[REDACTED_EMAIL]',
                $result,
            );

            // IPv4 addresses.
            $result = $this->replacePattern(
                '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/',
                '[REDACTED_IP]',
                $result,
            );

            // Credit-card-like 13-19 digit sequences (with optional spaces or hyphens).
            $result = $this->replacePattern(
                '/\b(?:\d[ -]*?){13,19}\b/',
                '[REDACTED_CARD]',
                $result,
            );

            // International / national phone numbers (e.g. +1-555-123-4567, +49 30 123456).
            $result = $this->replacePattern(
                '/(?<!\w)(?:\+\d{1,3}[\s.-]?)?(?:\(\d{2,4}\)[\s.-]?|\d{2,4}[\s.-])\d{3,4}[\s.-]\d{3,4}\b/',
                '[REDACTED_PHONE]',
                $result,
            );
        }

        return $result;
    }

    private function replacePattern(string $pattern, string $replacement, string $subject): string
    {
        $replaced = preg_replace($pattern, $replacement, $subject);

        return is_string($replaced) ? $replaced : $subject;
    }
}
