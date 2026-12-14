<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * Signed one-click unsubscribe tokens for notification email.
 *
 * RFC 8058 requires a URL that unsubscribes on a POST with no confirmation page; that URL must not be
 * forgeable and must not need a server-side row per email. A token is therefore
 * `<base64url(userId:type)>.<base64url(HMAC-SHA256)>` and is verified in constant time.
 *
 * Two properties are deliberate: the token **names the type**, so one unsubscribe link cannot be
 * replayed to turn off every notification type; and a tampered token fails closed rather than being
 * interpreted as "some user".
 */
final class UnsubscribeToken
{
    public function __construct(
        private readonly string $secret,
    ) {
    }

    public function for(string $userId, string $type): string
    {
        $payload = $userId . ':' . $type;

        return $this->base64Url($payload) . '.' . $this->base64Url($this->signature($payload));
    }

    /**
     * @return array{userId: string, type: string}|null Null on any invalid token.
     */
    public function parse(string $token): ?array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2) {
            return null;
        }

        $payload = $this->base64UrlDecode($parts[0]);
        $signature = $this->base64UrlDecode($parts[1]);

        if ($payload === null || $signature === null) {
            return null;
        }

        if (!hash_equals($this->signature($payload), $signature)) {
            return null;
        }

        $separator = strrpos($payload, ':');

        if ($separator === false) {
            return null;
        }

        $userId = substr($payload, 0, $separator);
        $type = substr($payload, $separator + 1);

        if ($userId === '' || !in_array($type, NotificationType::ALL, true)) {
            return null;
        }

        return ['userId' => $userId, 'type' => $type];
    }

    private function signature(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret, true);
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
