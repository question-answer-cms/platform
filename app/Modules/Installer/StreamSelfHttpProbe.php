<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Built-in PHP stream self-probe for private-path HTTP exposure checks (INS-001).
 */
final class StreamSelfHttpProbe implements SelfHttpProbe
{
    public function __construct(
        private readonly int $timeoutSeconds = 3,
    ) {
    }

    public function probeStatus(string $url): int
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $this->timeoutSeconds,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
            ],
        ]);

        $stream = @fopen($url, 'rb', false, $context);

        if ($stream === false) {
            return 0;
        }

        $meta = stream_get_meta_data($stream);
        fclose($stream);

        $headers = $meta['wrapper_data'] ?? [];

        if (!is_array($headers) || !isset($headers[0]) || !is_string($headers[0])) {
            return 0;
        }

        if (preg_match('/^HTTP\/\S+\s+([0-9]{3})\b/', $headers[0], $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }
}
