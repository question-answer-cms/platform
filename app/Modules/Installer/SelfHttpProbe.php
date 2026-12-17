<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Self-request HTTP probe used solely during preflight to verify that private paths
 * (storage/, config/, .env) do not answer publicly over HTTP (INS-001).
 */
interface SelfHttpProbe
{
    /**
     * Perform a bounded GET/HEAD request to the application's own URL and return the HTTP
     * status code, or 0 if the connection was refused/unreachable.
     */
    public function probeStatus(string $url): int;
}
