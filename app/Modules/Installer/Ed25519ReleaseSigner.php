<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Detached Ed25519 signing abstraction for release metadata envelopes (INS-006).
 */
interface Ed25519ReleaseSigner
{
    /**
     * Sign a canonical payload string and return the raw 64-byte signature.
     */
    public function sign(string $payload): string;
}
