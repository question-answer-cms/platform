<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Request;

/**
 * Scoped draft-only MCP write tool registry (MCP-004, SEC-E-02).
 *
 * Exposes four draft-only write tools (propose_answer_draft, propose_clarification_draft,
 * submit_feedback_draft, propose_translation_draft). Every tool requires an explicit,
 * enabled BCP 47 locale, a write scope (mcp:write:drafts), and the same server-side
 * Authorizer ability as the web form, and persists unpublished Visibility::DRAFT records
 * that require human approval before publication.
 */
final class McpDraftMutationRegistry
{
    public const TOOL_PROPOSE_ANSWER_DRAFT = 'propose_answer_draft';
    public const TOOL_PROPOSE_CLARIFICATION_DRAFT = 'propose_clarification_draft';
    public const TOOL_SUBMIT_FEEDBACK_DRAFT = 'submit_feedback_draft';
    public const TOOL_PROPOSE_TRANSLATION_DRAFT = 'propose_translation_draft';

    public const ABILITY_ANSWER_CREATE = 'answer.create';
    public const ABILITY_CLARIFICATION_CREATE = 'clarification.create';
    public const ABILITY_FEEDBACK_CREATE = 'feedback.create';
    public const ABILITY_TRANSLATION_CREATE = 'translation.create';

    private const LOCALE_TAG_PATTERN = '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}$/';
    private const MAX_TAG_LENGTH = 35;
    private const MAX_BODY_LENGTH = 20000;
    private const MAX_TITLE_LENGTH = 300;

    /**
     * @var list<string>
     */
    private const FORBIDDEN_PUBLISH_KEYS = [
        'publish',
        'published',
        'visibility',
        'status',
        'auto_publish',
        'autoPublish',
        'approve',
        'approved',
    ];

    /**
     * @var list<string>
     */
    private const ALLOWED_FEEDBACK_CATEGORIES = [
        'helpful',
        'outdated',
        'inaccurate',
        'needs_clarification',
        'other',
    ];

    /** @var list<string> */
    private readonly array $availableLocales;

    /**
     * @param list<string> $availableLocales
     */
    public function __construct(
        private readonly McpAuthorizationGuard $authorizationGuard,
        private readonly McpDraftStore $draftStore,
        array $availableLocales,
    ) {
        if ($availableLocales === []) {
            throw new InvalidArgumentException('At least one enabled locale is required for MCP draft mutations.');
        }

        $this->availableLocales = $availableLocales;
    }

    /**
     * Register draft write tools (and optionally compose with McpReadOnlyRegistry) on StreamableHttpTransport.
     */
    public function registerOn(StreamableHttpTransport $transport, ?McpReadOnlyRegistry $readOnlyRegistry = null): void
    {
        if ($readOnlyRegistry !== null) {
            $readOnlyRegistry->registerOn($transport);
        }

        $mutations = $this;

        $transport->registerHandler('tools/list', new class ($mutations, $readOnlyRegistry) implements McpMethodHandler {
            public function __construct(
                private readonly McpDraftMutationRegistry $mutations,
                private readonly ?McpReadOnlyRegistry $readOnly,
            ) {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                $tools = $this->readOnly !== null
                    ? $this->readOnly->handleToolsList($httpRequest)['tools']
                    : [];

                return [
                    'tools' => array_merge($tools, $this->mutations->toolDefinitions()),
                ];
            }
        });

        $transport->registerHandler('tools/call', new class ($mutations, $readOnlyRegistry) implements McpMethodHandler {
            public function __construct(
                private readonly McpDraftMutationRegistry $mutations,
                private readonly ?McpReadOnlyRegistry $readOnly,
            ) {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                $name = $rpc->params['name'] ?? null;

                if (is_string($name) && $this->mutations->supportsTool($name)) {
                    return $this->mutations->handleToolsCall($rpc, $httpRequest);
                }

                if ($this->readOnly !== null) {
                    return $this->readOnly->handleToolsCall($rpc, $httpRequest);
                }

                throw new McpRpcException(
                    McpProtocol::ERROR_INVALID_PARAMS,
                    sprintf('Unknown MCP tool "%s".', is_string($name) ? $name : ''),
                );
            }
        });
    }

    public function supportsTool(string $name): bool
    {
        return in_array($name, [
            self::TOOL_PROPOSE_ANSWER_DRAFT,
            self::TOOL_PROPOSE_CLARIFICATION_DRAFT,
            self::TOOL_SUBMIT_FEEDBACK_DRAFT,
            self::TOOL_PROPOSE_TRANSLATION_DRAFT,
        ], true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toolDefinitions(): array
    {
        $draftAnnotations = [
            'readOnlyHint' => false,
            'destructiveHint' => false,
            'idempotentHint' => false,
            'openWorldHint' => false,
        ];

        return [
            [
                'name' => self::TOOL_PROPOSE_ANSWER_DRAFT,
                'description' => 'Propose an unpublished answer draft for human approval (never publishes directly).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'question_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                        'locale' => ['type' => 'string'],
                        'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_BODY_LENGTH],
                    ],
                    'required' => ['question_id', 'locale', 'body'],
                    'additionalProperties' => false,
                ],
                'annotations' => $draftAnnotations,
            ],
            [
                'name' => self::TOOL_PROPOSE_CLARIFICATION_DRAFT,
                'description' => 'Propose an unpublished clarification draft for human approval.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                        'locale' => ['type' => 'string'],
                        'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_BODY_LENGTH],
                    ],
                    'required' => ['target_id', 'locale', 'body'],
                    'additionalProperties' => false,
                ],
                'annotations' => $draftAnnotations,
            ],
            [
                'name' => self::TOOL_SUBMIT_FEEDBACK_DRAFT,
                'description' => 'Submit a feedback draft for editorial review (never modifies published content).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                        'locale' => ['type' => 'string'],
                        'category' => ['type' => 'string', 'enum' => self::ALLOWED_FEEDBACK_CATEGORIES],
                        'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_BODY_LENGTH],
                    ],
                    'required' => ['target_id', 'locale', 'category', 'body'],
                    'additionalProperties' => false,
                ],
                'annotations' => $draftAnnotations,
            ],
            [
                'name' => self::TOOL_PROPOSE_TRANSLATION_DRAFT,
                'description' => 'Propose an unpublished translation draft for human editorial approval.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'target_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                        'source_locale' => ['type' => 'string'],
                        'locale' => ['type' => 'string'],
                        'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_TITLE_LENGTH],
                        'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_BODY_LENGTH],
                    ],
                    'required' => ['target_id', 'source_locale', 'locale', 'title', 'body'],
                    'additionalProperties' => false,
                ],
                'annotations' => $draftAnnotations,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handleToolsCall(McpJsonRpcRequest $rpc, Request $request, ?int $now = null): array
    {
        $name = $rpc->params['name'] ?? null;

        if (!is_string($name) || !$this->supportsTool($name)) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Unsupported MCP write tool "%s".', is_string($name) ? $name : ''),
            );
        }

        $arguments = $rpc->params['arguments'] ?? [];

        if (!is_array($arguments) || (count($arguments) > 0 && array_is_list($arguments))) {
            throw new McpRpcException(McpProtocol::ERROR_INVALID_PARAMS, 'Tool call "arguments" must be an object.');
        }

        /** @var array<string, mixed> $arguments */
        $this->rejectPublishOverrides($arguments);

        $draft = match ($name) {
            self::TOOL_PROPOSE_ANSWER_DRAFT => $this->proposeAnswerDraft($arguments, $request, $now),
            self::TOOL_PROPOSE_CLARIFICATION_DRAFT => $this->proposeClarificationDraft($arguments, $request, $now),
            self::TOOL_SUBMIT_FEEDBACK_DRAFT => $this->submitFeedbackDraft($arguments, $request, $now),
            self::TOOL_PROPOSE_TRANSLATION_DRAFT => $this->proposeTranslationDraft($arguments, $request, $now),
            default => throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Unsupported MCP write tool "%s".', $name),
            ),
        };

        $payload = [
            'tool' => $name,
            'draft' => $draft->toArray(),
            'notice' => 'Saved as an unpublished draft. Human editorial approval is required before publication.',
        ];

        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
            ],
            'structuredContent' => $payload,
            'isError' => false,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function proposeAnswerDraft(array $arguments, Request $request, ?int $now): McpDraftRecord
    {
        $questionId = $this->requireNonEmptyString($arguments, 'question_id', 128);
        $locale = $this->requireExplicitEnabledLocale($arguments, 'locale');
        $body = $this->requireNonEmptyString($arguments, 'body', self::MAX_BODY_LENGTH);

        $ctx = $this->authorizationGuard->authorizeAndAudit(
            request: $request,
            toolName: self::TOOL_PROPOSE_ANSWER_DRAFT,
            requiredScope: McpAuthorizationGuard::SCOPE_WRITE_DRAFTS,
            ability: self::ABILITY_ANSWER_CREATE,
            resource: $questionId,
            targetType: 'answer_draft',
            targetId: $questionId,
            requireToken: true,
            now: $now,
        );

        return $this->persistDraft(
            draftType: McpDraftRecord::TYPE_ANSWER,
            targetId: $questionId,
            locale: $locale,
            body: $body,
            ctx: $ctx,
            now: $now,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function proposeClarificationDraft(array $arguments, Request $request, ?int $now): McpDraftRecord
    {
        $targetId = $this->requireNonEmptyString($arguments, 'target_id', 128);
        $locale = $this->requireExplicitEnabledLocale($arguments, 'locale');
        $body = $this->requireNonEmptyString($arguments, 'body', self::MAX_BODY_LENGTH);

        $ctx = $this->authorizationGuard->authorizeAndAudit(
            request: $request,
            toolName: self::TOOL_PROPOSE_CLARIFICATION_DRAFT,
            requiredScope: McpAuthorizationGuard::SCOPE_WRITE_DRAFTS,
            ability: self::ABILITY_CLARIFICATION_CREATE,
            resource: $targetId,
            targetType: 'clarification_draft',
            targetId: $targetId,
            requireToken: true,
            now: $now,
        );

        return $this->persistDraft(
            draftType: McpDraftRecord::TYPE_CLARIFICATION,
            targetId: $targetId,
            locale: $locale,
            body: $body,
            ctx: $ctx,
            now: $now,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function submitFeedbackDraft(array $arguments, Request $request, ?int $now): McpDraftRecord
    {
        $targetId = $this->requireNonEmptyString($arguments, 'target_id', 128);
        $locale = $this->requireExplicitEnabledLocale($arguments, 'locale');
        $category = $this->requireNonEmptyString($arguments, 'category', 64);
        $body = $this->requireNonEmptyString($arguments, 'body', self::MAX_BODY_LENGTH);

        if (!in_array($category, self::ALLOWED_FEEDBACK_CATEGORIES, true)) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Unsupported feedback category "%s".', $category),
            );
        }

        $ctx = $this->authorizationGuard->authorizeAndAudit(
            request: $request,
            toolName: self::TOOL_SUBMIT_FEEDBACK_DRAFT,
            requiredScope: McpAuthorizationGuard::SCOPE_WRITE_DRAFTS,
            ability: self::ABILITY_FEEDBACK_CREATE,
            resource: $targetId,
            targetType: 'feedback_draft',
            targetId: $targetId,
            requireToken: true,
            now: $now,
        );

        return $this->persistDraft(
            draftType: McpDraftRecord::TYPE_FEEDBACK,
            targetId: $targetId,
            locale: $locale,
            body: $body,
            ctx: $ctx,
            now: $now,
            category: $category,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function proposeTranslationDraft(array $arguments, Request $request, ?int $now): McpDraftRecord
    {
        $targetId = $this->requireNonEmptyString($arguments, 'target_id', 128);
        $sourceLocale = $this->requireExplicitEnabledLocale($arguments, 'source_locale');
        $locale = $this->requireExplicitEnabledLocale($arguments, 'locale');
        $title = $this->requireNonEmptyString($arguments, 'title', self::MAX_TITLE_LENGTH);
        $body = $this->requireNonEmptyString($arguments, 'body', self::MAX_BODY_LENGTH);

        if (strcasecmp($sourceLocale, $locale) === 0) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                'Translation target "locale" must differ from "source_locale".',
            );
        }

        $ctx = $this->authorizationGuard->authorizeAndAudit(
            request: $request,
            toolName: self::TOOL_PROPOSE_TRANSLATION_DRAFT,
            requiredScope: McpAuthorizationGuard::SCOPE_WRITE_DRAFTS,
            ability: self::ABILITY_TRANSLATION_CREATE,
            resource: $targetId,
            targetType: 'translation_draft',
            targetId: $targetId,
            requireToken: true,
            now: $now,
        );

        return $this->persistDraft(
            draftType: McpDraftRecord::TYPE_TRANSLATION,
            targetId: $targetId,
            locale: $locale,
            body: $body,
            ctx: $ctx,
            now: $now,
            sourceLocale: $sourceLocale,
            title: $title,
        );
    }

    private function persistDraft(
        string $draftType,
        string $targetId,
        string $locale,
        string $body,
        McpAuthorizedContext $ctx,
        ?int $now,
        ?string $sourceLocale = null,
        ?string $title = null,
        ?string $category = null,
    ): McpDraftRecord {
        $authorUserId = $ctx->actor->userId;

        if ($authorUserId === null || $authorUserId === '') {
            throw new McpRpcException(
                McpProtocol::ERROR_UNAUTHORIZED,
                'Authenticated user identity is required to create an MCP draft.',
                401,
            );
        }

        $draft = new McpDraftRecord(
            draftId: 'mcpdraft_' . bin2hex(random_bytes(12)),
            draftType: $draftType,
            targetId: $targetId,
            locale: $locale,
            body: $body,
            authorUserId: $authorUserId,
            tokenId: $ctx->tokenId,
            createdAt: $now ?? time(),
            sourceLocale: $sourceLocale,
            title: $title,
            category: $category,
        );

        $this->draftStore->save($draft);

        return $draft;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function rejectPublishOverrides(array $arguments): void
    {
        foreach (self::FORBIDDEN_PUBLISH_KEYS as $key) {
            if (array_key_exists($key, $arguments)) {
                throw new McpRpcException(
                    McpProtocol::ERROR_INVALID_PARAMS,
                    sprintf(
                        'Parameter "%s" is forbidden: MCP write tools create unpublished drafts only; publishing requires human approval.',
                        $key,
                    ),
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function requireExplicitEnabledLocale(array $arguments, string $key): string
    {
        $raw = $this->requireNonEmptyString($arguments, $key, self::MAX_TAG_LENGTH);

        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1 || preg_match(self::LOCALE_TAG_PATTERN, $raw) !== 1) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Parameter "%s" must be a valid BCP 47 language tag.', $key),
            );
        }

        foreach ($this->availableLocales as $available) {
            if (strcasecmp($available, $raw) === 0) {
                return $available;
            }
        }

        throw new McpRpcException(
            McpProtocol::ERROR_INVALID_PARAMS,
            sprintf('Parameter "%s" locale "%s" is not enabled on this site.', $key, $raw),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function requireNonEmptyString(array $arguments, string $key, int $maxLength): string
    {
        $value = $arguments[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Parameter "%s" must be a non-empty string.', $key),
            );
        }

        $trimmed = trim($value);

        if (strlen($trimmed) > $maxLength) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Parameter "%s" exceeds maximum length of %d bytes.', $key, $maxLength),
            );
        }

        return $trimmed;
    }
}
