<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Immutable draft proposal created by a scoped MCP write tool (MCP-004, SEC-E-02).
 *
 * Enforces draft-only persistence at the type level: visibility is always
 * Visibility::DRAFT, published is always false, and human approval is always required.
 */
final readonly class McpDraftRecord
{
    public const TYPE_ANSWER = 'answer_draft';
    public const TYPE_CLARIFICATION = 'clarification_draft';
    public const TYPE_FEEDBACK = 'feedback_draft';
    public const TYPE_TRANSLATION = 'translation_draft';

    public const STATUS_PENDING_APPROVAL = 'pending_human_approval';

    public Visibility $visibility;
    public string $status;
    public bool $published;

    public function __construct(
        public string $draftId,
        public string $draftType,
        public string $targetId,
        public string $locale,
        public string $body,
        public string $authorUserId,
        public ?string $tokenId,
        public int $createdAt,
        public ?string $sourceLocale = null,
        public ?string $title = null,
        public ?string $category = null,
    ) {
        $allowedTypes = [
            self::TYPE_ANSWER,
            self::TYPE_CLARIFICATION,
            self::TYPE_FEEDBACK,
            self::TYPE_TRANSLATION,
        ];

        if (!in_array($draftType, $allowedTypes, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported MCP draft type "%s".', $draftType));
        }

        $this->visibility = Visibility::DRAFT;
        $this->status = self::STATUS_PENDING_APPROVAL;
        $this->published = false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'draftId' => $this->draftId,
            'draftType' => $this->draftType,
            'targetId' => $this->targetId,
            'locale' => $this->locale,
            'sourceLocale' => $this->sourceLocale,
            'title' => $this->title,
            'category' => $this->category,
            'visibility' => $this->visibility->value,
            'status' => $this->status,
            'published' => $this->published,
            'requiresHumanApproval' => true,
            'authorUserId' => $this->authorUserId,
            'tokenId' => $this->tokenId,
            'createdAt' => $this->createdAt,
        ];
    }
}
