<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable AI-generated draft answer or clarification (AI-003, SEC-E-01, SEC-E-02).
 *
 * Always carries the `ai_generated_draft` label and starts unpublished (`status = draft`,
 * `published = false`). Only an explicit human approval transitions it to published.
 */
final readonly class AiDraft
{
    public const KIND_ANSWER = 'answer';
    public const KIND_CLARIFICATION = 'clarification';

    public const LABEL_AI_DRAFT = 'ai_generated_draft';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public function __construct(
        public string $draftId,
        public string $kind,
        public string $questionId,
        public string $locale,
        public string $body,
        public string $label,
        public string $status,
        public bool $published,
        public string $requestedByUserId,
        public string $providerId,
        public string $model,
        public int $createdAt,
        public ?string $reviewedByUserId = null,
        public ?int $reviewedAt = null,
    ) {
        if (!in_array($this->kind, [self::KIND_ANSWER, self::KIND_CLARIFICATION], true)) {
            throw new InvalidArgumentException(sprintf('Invalid AI draft kind "%s".', $this->kind));
        }

        if ($this->label !== self::LABEL_AI_DRAFT) {
            throw new InvalidArgumentException('AI drafts must carry the ai_generated_draft label.');
        }

        if (!in_array($this->status, [self::STATUS_DRAFT, self::STATUS_APPROVED, self::STATUS_REJECTED], true)) {
            throw new InvalidArgumentException(sprintf('Invalid AI draft status "%s".', $this->status));
        }

        if ($this->published && $this->status !== self::STATUS_APPROVED) {
            throw new InvalidArgumentException('An AI draft cannot be published without human approval.');
        }
    }

    public function withApproval(string $reviewerUserId, int $reviewedAt): self
    {
        if (trim($reviewerUserId) === '') {
            throw new InvalidArgumentException('Reviewer user ID must not be empty.');
        }

        return new self(
            draftId: $this->draftId,
            kind: $this->kind,
            questionId: $this->questionId,
            locale: $this->locale,
            body: $this->body,
            label: $this->label,
            status: self::STATUS_APPROVED,
            published: true,
            requestedByUserId: $this->requestedByUserId,
            providerId: $this->providerId,
            model: $this->model,
            createdAt: $this->createdAt,
            reviewedByUserId: $reviewerUserId,
            reviewedAt: $reviewedAt,
        );
    }

    public function withRejection(string $reviewerUserId, int $reviewedAt): self
    {
        if (trim($reviewerUserId) === '') {
            throw new InvalidArgumentException('Reviewer user ID must not be empty.');
        }

        return new self(
            draftId: $this->draftId,
            kind: $this->kind,
            questionId: $this->questionId,
            locale: $this->locale,
            body: $this->body,
            label: $this->label,
            status: self::STATUS_REJECTED,
            published: false,
            requestedByUserId: $this->requestedByUserId,
            providerId: $this->providerId,
            model: $this->model,
            createdAt: $this->createdAt,
            reviewedByUserId: $reviewerUserId,
            reviewedAt: $reviewedAt,
        );
    }
}
