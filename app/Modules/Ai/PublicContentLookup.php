<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Server-side lookup verifying whether a cited content ID exists on this site and
 * is publicly visible (AI-004).
 */
interface PublicContentLookup
{
    public function inspect(string $contentId): AiCitationLookupResult;
}
