<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Ai\AiCitation;
use QuestionAnswer\Modules\Ai\AiCitationLookupResult;
use QuestionAnswer\Modules\Ai\AiDraft;
use QuestionAnswer\Modules\Ai\GroundedCitationVerifier;
use QuestionAnswer\Modules\Ai\InMemoryAiDraftRepository;
use QuestionAnswer\Modules\Ai\PublicContentLookup;
use QuestionAnswer\Modules\Ai\RemovedCitationFlag;

/**
 * Positive and fail-closed negative tests for grounded AI citations, fabricated/private
 * citation removal and flagging, and stored provenance (AI-004, SEC-D-04, SEC-J-01).
 */
final class GroundedCitationsAndProvenanceTest extends TestCase
{
    public function testVerifiedPublicRetrievedCitationsArePreservedWithProvenance(): void
    {
        $lookup = $this->createLookup([
            'q:12' => AiCitationLookupResult::foundPublic(new AiCitation('q:12', 'SMTP TLS Guide', '/questions/12')),
            'a:55' => AiCitationLookupResult::foundPublic(new AiCitation('a:55', 'STARTTLS Answer', '/questions/12#answer-55')),
        ]);
        $repository = new InMemoryAiDraftRepository();
        $verifier = new GroundedCitationVerifier($lookup, $repository);

        $draft = $this->createDraft(
            'Configure port 587 [cite:q:12] and verify certificates [cite:a:55].',
            providerId: 'openai-main',
            model: 'gpt-4o-mini',
            createdAt: 1797700000,
        );

        $result = $verifier->verify($draft, ['a:55', 'q:12']);

        self::assertFalse($result->hasRemovedCitations());
        self::assertCount(2, $result->verifiedCitations);
        self::assertSame('q:12', $result->verifiedCitations[0]->contentId);
        self::assertSame('/questions/12', $result->verifiedCitations[0]->canonicalPath);
        self::assertSame('a:55', $result->verifiedCitations[1]->contentId);
        self::assertStringContainsString('[cite:q:12]', $result->draft->body);
        self::assertStringContainsString('[cite:a:55]', $result->draft->body);

        // Provenance stores provider, model, timestamp, and sorted retrieved IDs.
        self::assertSame('openai-main', $result->provenance->providerId);
        self::assertSame('gpt-4o-mini', $result->provenance->model);
        self::assertSame(1797700000, $result->provenance->generatedAt);
        self::assertSame(['a:55', 'q:12'], $result->provenance->retrievedSourceIds);
        self::assertSame(
            [
                'provider_id' => 'openai-main',
                'model' => 'gpt-4o-mini',
                'generated_at' => 1797700000,
                'retrieved_source_ids' => ['a:55', 'q:12'],
            ],
            $result->provenance->toArray(),
        );

        // Persisted draft stays unpublished.
        $stored = $repository->findById($draft->draftId);
        self::assertNotNull($stored);
        self::assertFalse($stored->published);
    }

    public function testFabricatedAndPrivateCitationsAreRemovedAndFlagged(): void
    {
        $lookup = $this->createLookup([
            'q:12' => AiCitationLookupResult::foundPublic(new AiCitation('q:12', 'Public Guide', '/questions/12')),
            'q:private-7' => AiCitationLookupResult::foundPrivate(),
            'q:unretrieved-9' => AiCitationLookupResult::foundPublic(new AiCitation('q:unretrieved-9', 'Other Public', '/questions/9')),
        ]);
        $repository = new InMemoryAiDraftRepository();
        $verifier = new GroundedCitationVerifier($lookup, $repository);

        $draft = $this->createDraft(
            'Valid [cite:q:12], fabricated [cite:q:99999], private [cite:q:private-7], unretrieved [cite:q:unretrieved-9], external [cite:https://evil.example/x].',
        );

        // Even if q:private-7 were passed in retrievedSourceIds, live visibility check must still strip it.
        $result = $verifier->verify($draft, ['q:12', 'q:private-7']);

        self::assertTrue($result->hasRemovedCitations());
        self::assertCount(1, $result->verifiedCitations);
        self::assertSame('q:12', $result->verifiedCitations[0]->contentId);

        // Unverifiable markers are removed from the cleaned draft body.
        self::assertStringContainsString('[cite:q:12]', $result->draft->body);
        self::assertStringNotContainsString('q:99999', $result->draft->body);
        self::assertStringNotContainsString('q:private-7', $result->draft->body);
        self::assertStringNotContainsString('q:unretrieved-9', $result->draft->body);
        self::assertStringNotContainsString('evil.example', $result->draft->body);

        // Every removed citation is flagged with its exact reason code.
        self::assertCount(4, $result->removedCitations);
        self::assertSame('q:99999', $result->removedCitations[0]->citedId);
        self::assertSame(RemovedCitationFlag::REASON_NOT_FOUND, $result->removedCitations[0]->reason);
        self::assertSame('q:private-7', $result->removedCitations[1]->citedId);
        self::assertSame(RemovedCitationFlag::REASON_NOT_PUBLIC, $result->removedCitations[1]->reason);
        self::assertSame('q:unretrieved-9', $result->removedCitations[2]->citedId);
        self::assertSame(RemovedCitationFlag::REASON_NOT_RETRIEVED, $result->removedCitations[2]->reason);
        self::assertSame('https://evil.example/x', $result->removedCitations[3]->citedId);
        self::assertSame(RemovedCitationFlag::REASON_EXTERNAL_URL, $result->removedCitations[3]->reason);

        // Stored draft reflects the cleaned body without fabricated or private citations.
        $stored = $repository->findById($draft->draftId);
        self::assertNotNull($stored);
        self::assertStringNotContainsString('q:private-7', $stored->body);
        self::assertStringNotContainsString('q:99999', $stored->body);
    }

    private function createDraft(
        string $body,
        string $providerId = 'openai-main',
        string $model = 'gpt-test',
        int $createdAt = 1797700000,
    ): AiDraft {
        return new AiDraft(
            draftId: 'aidraft_test01',
            kind: AiDraft::KIND_ANSWER,
            questionId: 'q:42',
            locale: 'en',
            body: $body,
            label: AiDraft::LABEL_AI_DRAFT,
            status: AiDraft::STATUS_DRAFT,
            published: false,
            requestedByUserId: 'user-1',
            providerId: $providerId,
            model: $model,
            createdAt: $createdAt,
        );
    }

    /**
     * @param array<string, AiCitationLookupResult> $entries
     */
    private function createLookup(array $entries): PublicContentLookup
    {
        return new class ($entries) implements PublicContentLookup {
            /**
             * @param array<string, AiCitationLookupResult> $entries
             */
            public function __construct(private readonly array $entries)
            {
            }

            public function inspect(string $contentId): AiCitationLookupResult
            {
                return $this->entries[$contentId] ?? AiCitationLookupResult::notFound();
            }
        };
    }
}
