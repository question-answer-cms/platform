<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Computes and verifies HMAC-SHA256 webhook signatures with a bounded replay window (API-005).
 */
final class WebhookSigner
{
    public const HEADER_SIGNATURE = 'X-QA-Signature';
    public const HEADER_TIMESTAMP = 'X-QA-Timestamp';
    public const DEFAULT_REPLAY_WINDOW_SECONDS = 300;

    private const SIGNATURE_PATTERN = '/^t=(\d{1,12}),v1=([0-9a-f]{64})$/';

    public function sign(string $secret, int $timestamp, string $body): string
    {
        $mac = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        return sprintf('t=%d,v1=%s', $timestamp, $mac);
    }

    public function verify(
        string $secret,
        string $signatureHeader,
        string $body,
        int $now,
        int $replayWindowSeconds = self::DEFAULT_REPLAY_WINDOW_SECONDS,
    ): bool {
        if ($secret === '' || $replayWindowSeconds < 0) {
            return false;
        }

        if (preg_match(self::SIGNATURE_PATTERN, trim($signatureHeader), $matches) !== 1) {
            return false;
        }

        $timestamp = (int) $matches[1];
        $providedMac = $matches[2];

        if (abs($now - $timestamp) > $replayWindowSeconds) {
            return false;
        }

        $expectedMac = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        return hash_equals($expectedMac, $providedMac);
    }
}
