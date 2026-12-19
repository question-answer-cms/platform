<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use Closure;
use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;
use Throwable;

/**
 * Generates labelled AI draft answers and clarifications that always remain unpublished
 * until an authorized human reviewer explicitly approves them (AI-003, SEC-E-01, SEC-E-02).
 *
 * Security invariants:
 * - Anonymous and `pending_mfa` actors are refused immediately.
 * - Object-level authorization is enforced via `Authorizer::authorize()`.
 * - Non-public retrieved snippets are refused fail-closed before prompt assembly.
 * - All retrieved content is passed to the model strictly as quoted untrusted data.
 * - Model output is stored as inert draft text (`status = draft`, `published = false`,
 *   `label = ai_generated_draft`) and can NEVER auto-publish or invoke privileged actions.
 */
final class AiDraftService
{
    public const ABILITY_REQUEST_DRAFT = 'ai.draft.create';
    public const ABILITY_APPROVE_DRAFT = 'ai.draft.approve';
    public const ABILITY_REJECT_DRAFT = 'ai.draft.reject';

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param callable(): int|null $clock
     */
    public function __construct(
        private readonly AiProvider $provider,
        private readonly Authorizer $authorizer,
        private readonly AiDraftRepository $repository,
        private readonly AiPromptQuoter $quoter = new AiPromptQuoter(),
        private readonly ?AuditLogger $audit = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    /**
     * Request a labelled, unpublished AI draft answer or clarification for a question.
     *
     * @param list<AiContextSnippet> $snippets
     *
     * @throws AiDraftAccessDenied
     * @throws AiBudgetExceededException
     * @throws AiProviderException
     */
    public function requestDraft(
        Actor $actor,
        string $kind,
        string $questionId,
        string $questionText,
        string $locale,
        array $snippets = [],
        int $maxTokens = 512,
    ): AiDraft {
        $actorUserId = $this->assertAuthorized($actor, self::ABILITY_REQUEST_DRAFT, $questionId);

        if (!in_array($kind, [AiDraft::KIND_ANSWER, AiDraft::KIND_CLARIFICATION], true)) {
            throw new InvalidArgumentException(sprintf('Invalid AI draft kind "%s".', $kind));
        }

        if (trim($questionId) === '' || trim($questionText) === '') {
            throw new InvalidArgumentException('Question ID and text must not be empty.');
        }

        foreach ($snippets as $snippet) {
            if (!$snippet->isPublic) {
                throw AiBudgetExceededException::because(
                    AiBudgetExceededException::REASON_DATA_POLICY_DENIED,
                    sprintf('Non-public content snippet "%s" cannot be sent to an external AI provider.', $snippet->id),
                );
            }
        }

        $messages = $this->quoter->buildDraftMessages($kind, $questionId, $questionText, $locale, $snippets);

        $response = $this->provider->complete(new AiCompletionRequest(
            messages: $messages,
            maxTokens: $maxTokens,
            temperature: 0.2,
            locale: $locale,
        ));

        $draftId = 'aidraft_' . bin2hex(random_bytes(8));
        $now = ($this->clock)();

        // Model output is strictly inert draft text: always labelled, never auto-published (SEC-E-01).
        $draft = new AiDraft(
            draftId: $draftId,
            kind: $kind,
            questionId: $questionId,
            locale: $locale,
            body: $response->content,
            label: AiDraft::LABEL_AI_DRAFT,
            status: AiDraft::STATUS_DRAFT,
            published: false,
            requestedByUserId: $actorUserId,
            providerId: $response->providerId,
            model: $response->model,
            createdAt: $now,
        );

        $this->repository->save($draft);

        $this->audit?->record('ai.draft.created', $actorUserId, 'ai_draft', $draftId, 'success', [
            'kind' => $kind,
            'question_id' => $questionId,
            'provider_id' => $response->providerId,
            'model' => $response->model,
            'published' => false,
        ]);

        return $draft;
    }

    /**
     * Approve and publish an AI-generated draft after explicit human review (SEC-E-02).
     *
     * @throws AiDraftAccessDenied
     */
    public function approveDraft(Actor $actor, string $draftId): AiDraft
    {
        $reviewerUserId = $this->assertAuthorized($actor, self::ABILITY_APPROVE_DRAFT, $draftId);
        $draft = $this->requirePendingDraft($draftId);

        $approved = $draft->withApproval($reviewerUserId, ($this->clock)());
        $this->repository->save($approved);

        $this->audit?->record('ai.draft.approved', $reviewerUserId, 'ai_draft', $draftId, 'success', [
            'question_id' => $draft->questionId,
            'published' => true,
        ]);

        return $approved;
    }

    /**
     * Reject an AI-generated draft so it remains unpublished.
     *
     * @throws AiDraftAccessDenied
     */
    public function rejectDraft(Actor $actor, string $draftId): AiDraft
    {
        $reviewerUserId = $this->assertAuthorized($actor, self::ABILITY_REJECT_DRAFT, $draftId);
        $draft = $this->requirePendingDraft($draftId);

        $rejected = $draft->withRejection($reviewerUserId, ($this->clock)());
        $this->repository->save($rejected);

        $this->audit?->record('ai.draft.rejected', $reviewerUserId, 'ai_draft', $draftId, 'success', [
            'question_id' => $draft->questionId,
            'published' => false,
        ]);

        return $rejected;
    }

    private function assertAuthorized(Actor $actor, string $ability, string $resource): string
    {
        if (!$actor->isAuthenticated() || $actor->userId === null || $actor->userId === '') {
            $this->audit?->record($ability, $actor->userId, 'ai_draft', $resource, 'denied', [
                'reason' => 'unauthenticated_or_pending_mfa',
            ]);

            throw new AiDraftAccessDenied('An authenticated actor is required for AI draft operations.');
        }

        try {
            $this->authorizer->authorize($actor, $ability, $resource);
        } catch (Throwable $e) {
            $this->audit?->record($ability, $actor->userId, 'ai_draft', $resource, 'denied', [
                'reason' => 'policy_denied',
            ]);

            throw new AiDraftAccessDenied('Actor is not authorized to perform "' . $ability . '".', 0, $e);
        }

        return $actor->userId;
    }

    private function requirePendingDraft(string $draftId): AiDraft
    {
        $draft = $this->repository->findById($draftId);

        if ($draft === null) {
            throw new RuntimeException(sprintf('AI draft "%s" not found.', $draftId));
        }

        if ($draft->status !== AiDraft::STATUS_DRAFT) {
            throw new RuntimeException(sprintf('AI draft "%s" has already been reviewed (%s).', $draftId, $draft->status));
        }

        return $draft;
    }
}
