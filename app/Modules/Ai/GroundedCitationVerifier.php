<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Verifies every citation in an AI-generated draft against both the retrieved context set
 * and live server-side public visibility, removing and flagging any fabricated, private,
 * external, or unretrieved citations while attaching immutable provenance (AI-004).
 *
 * Inline citation syntax: `[cite:<id>]` (e.g. `[cite:q:42]`, `[cite:a:108]`).
 */
final class GroundedCitationVerifier
{
    private const CITE_PATTERN = '/\[cite:([^\]]+)\]/';

    public function __construct(
        private readonly PublicContentLookup $contentLookup,
        private readonly ?AiDraftRepository $repository = null,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Verify all citations in `$draft`, remove unverifiable ones from the body, record
     * flags, attach provenance, and optionally persist the cleaned draft.
     *
     * @param list<string> $retrievedSourceIds IDs of public site items actually retrieved for this draft.
     */
    public function verify(AiDraft $draft, array $retrievedSourceIds): GroundedDraftResult
    {
        $provenance = new AiProvenance(
            providerId: $draft->providerId,
            model: $draft->model,
            generatedAt: $draft->createdAt,
            retrievedSourceIds: $retrievedSourceIds,
        );

        $retrievedSet = array_fill_keys($provenance->retrievedSourceIds, true);

        /** @var array<string, AiCitation> $verifiedById */
        $verifiedById = [];
        /** @var list<RemovedCitationFlag> $removedFlags */
        $removedFlags = [];

        $cleanedBody = preg_replace_callback(
            self::CITE_PATTERN,
            function (array $matches) use ($retrievedSet, &$verifiedById, &$removedFlags): string {
                $rawId = trim($matches[1]);

                if ($rawId === '') {
                    $removedFlags[] = new RemovedCitationFlag('(empty)', RemovedCitationFlag::REASON_NOT_FOUND);

                    return '';
                }

                if (
                    str_starts_with($rawId, '//')
                    || preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $rawId) === 1
                ) {
                    $removedFlags[] = new RemovedCitationFlag($rawId, RemovedCitationFlag::REASON_EXTERNAL_URL);

                    return '';
                }

                $lookup = $this->contentLookup->inspect($rawId);

                if ($lookup->status === AiCitationLookupResult::STATUS_NOT_FOUND) {
                    $removedFlags[] = new RemovedCitationFlag($rawId, RemovedCitationFlag::REASON_NOT_FOUND);

                    return '';
                }

                if ($lookup->status === AiCitationLookupResult::STATUS_PRIVATE || $lookup->citation === null) {
                    $removedFlags[] = new RemovedCitationFlag($rawId, RemovedCitationFlag::REASON_NOT_PUBLIC);

                    return '';
                }

                if (!isset($retrievedSet[$rawId])) {
                    $removedFlags[] = new RemovedCitationFlag($rawId, RemovedCitationFlag::REASON_NOT_RETRIEVED);

                    return '';
                }

                $verifiedById[$rawId] = $lookup->citation;

                return '[cite:' . $rawId . ']';
            },
            $draft->body,
        );

        $normalizedBody = is_string($cleanedBody) ? trim((string) preg_replace('/[ \t]{2,}/', ' ', $cleanedBody)) : $draft->body;

        $cleanedDraft = new AiDraft(
            draftId: $draft->draftId,
            kind: $draft->kind,
            questionId: $draft->questionId,
            locale: $draft->locale,
            body: $normalizedBody,
            label: $draft->label,
            status: $draft->status,
            published: $draft->published,
            requestedByUserId: $draft->requestedByUserId,
            providerId: $draft->providerId,
            model: $draft->model,
            createdAt: $draft->createdAt,
            reviewedByUserId: $draft->reviewedByUserId,
            reviewedAt: $draft->reviewedAt,
        );

        $this->repository?->save($cleanedDraft);

        $this->audit?->record('ai.citations.verified', $draft->requestedByUserId, 'ai_draft', $draft->draftId, 'success', [
            'verified_count' => count($verifiedById),
            'removed_count' => count($removedFlags),
            'provider_id' => $provenance->providerId,
            'model' => $provenance->model,
        ]);

        return new GroundedDraftResult(
            draft: $cleanedDraft,
            provenance: $provenance,
            verifiedCitations: array_values($verifiedById),
            removedCitations: $removedFlags,
        );
    }
}
