<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Mcp;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Security\RateLimiter;

/**
 * Read-only MCP tool and resource registry (MCP-002).
 *
 * Exposes public Q&A search, question lookup, answer threads, and topic listing
 * with stable IDs, I18N-009 locale fallback disclosure, explicit untrusted-data
 * marking on all user-written text, and rate-limited anonymous read-only access.
 */
final class McpReadOnlyRegistry
{
    public const TOOL_SEARCH_QUESTIONS = 'search_questions';
    public const TOOL_GET_QUESTION = 'get_question';
    public const TOOL_GET_ANSWER_THREAD = 'get_answer_thread';
    public const TOOL_LIST_TOPICS = 'list_topics';

    public const MAX_SEARCH_LIMIT = 50;
    public const DEFAULT_SEARCH_LIMIT = 10;
    public const MAX_TOPIC_LIMIT = 100;
    public const DEFAULT_TOPIC_LIMIT = 50;

    public function __construct(
        private readonly McpReadOnlyDataSource $dataSource,
        private readonly McpLocaleContext $localeContext,
        private readonly RateLimiter $rateLimiter,
        private readonly bool $allowAnonymous = true,
        private readonly int $anonymousMaxRequests = 30,
        private readonly int $anonymousWindowSeconds = 60,
        private readonly ?McpAuthorizationGuard $authorizationGuard = null,
    ) {
    }

    public function registerOn(StreamableHttpTransport $transport): void
    {
        $registry = $this;

        $transport->registerHandler('tools/list', new class ($registry) implements McpMethodHandler {
            public function __construct(private readonly McpReadOnlyRegistry $registry)
            {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                return $this->registry->handleToolsList($httpRequest);
            }
        });

        $transport->registerHandler('tools/call', new class ($registry) implements McpMethodHandler {
            public function __construct(private readonly McpReadOnlyRegistry $registry)
            {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                return $this->registry->handleToolsCall($rpc, $httpRequest);
            }
        });

        $transport->registerHandler('resources/list', new class ($registry) implements McpMethodHandler {
            public function __construct(private readonly McpReadOnlyRegistry $registry)
            {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                return $this->registry->handleResourcesList($httpRequest);
            }
        });

        $transport->registerHandler('resources/templates/list', new class ($registry) implements McpMethodHandler {
            public function __construct(private readonly McpReadOnlyRegistry $registry)
            {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                return $this->registry->handleResourceTemplatesList($httpRequest);
            }
        });

        $transport->registerHandler('resources/read', new class ($registry) implements McpMethodHandler {
            public function __construct(private readonly McpReadOnlyRegistry $registry)
            {
            }

            public function handle(McpJsonRpcRequest $rpc, Request $httpRequest): array
            {
                return $this->registry->handleResourcesRead($rpc, $httpRequest);
            }
        });
    }

    /**
     * @return array{tools: list<array<string, mixed>>}
     */
    public function handleToolsList(Request $request): array
    {
        $this->enforceAnonymousAccessAndRateLimit($request);

        $readOnlyAnnotations = [
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ];

        return [
            'tools' => [
                [
                    'name' => self::TOOL_SEARCH_QUESTIONS,
                    'description' => 'Search public questions with stable IDs and locale fallback disclosure.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                            'locale' => ['type' => 'string'],
                            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_SEARCH_LIMIT],
                        ],
                        'required' => ['query'],
                        'additionalProperties' => false,
                    ],
                    'annotations' => $readOnlyAnnotations,
                ],
                [
                    'name' => self::TOOL_GET_QUESTION,
                    'description' => 'Retrieve a single public question by stable ID or slug.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                            'locale' => ['type' => 'string'],
                        ],
                        'required' => ['id'],
                        'additionalProperties' => false,
                    ],
                    'annotations' => $readOnlyAnnotations,
                ],
                [
                    'name' => self::TOOL_GET_ANSWER_THREAD,
                    'description' => 'Retrieve public answers and clarifications for a public question.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'question_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                            'locale' => ['type' => 'string'],
                        ],
                        'required' => ['question_id'],
                        'additionalProperties' => false,
                    ],
                    'annotations' => $readOnlyAnnotations,
                ],
                [
                    'name' => self::TOOL_LIST_TOPICS,
                    'description' => 'List public topics with stable IDs and question counts.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'locale' => ['type' => 'string'],
                            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_TOPIC_LIMIT],
                        ],
                        'additionalProperties' => false,
                    ],
                    'annotations' => $readOnlyAnnotations,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handleToolsCall(McpJsonRpcRequest $rpc, Request $request): array
    {
        $this->enforceAnonymousAccessAndRateLimit($request);

        $name = $rpc->params['name'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            throw new McpRpcException(McpProtocol::ERROR_INVALID_PARAMS, 'Tool call requires a non-empty string "name".');
        }

        $arguments = $rpc->params['arguments'] ?? [];

        if (!is_array($arguments) || (count($arguments) > 0 && array_is_list($arguments))) {
            throw new McpRpcException(McpProtocol::ERROR_INVALID_PARAMS, 'Tool call "arguments" must be an object.');
        }

        /** @var array<string, mixed> $arguments */
        $payload = match ($name) {
            self::TOOL_SEARCH_QUESTIONS => $this->callSearchQuestions($arguments, $request),
            self::TOOL_GET_QUESTION => $this->callGetQuestion($arguments, $request),
            self::TOOL_GET_ANSWER_THREAD => $this->callGetAnswerThread($arguments, $request),
            self::TOOL_LIST_TOPICS => $this->callListTopics($arguments, $request),
            default => throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Unknown or non-read-only tool "%s".', $name),
            ),
        };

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
     * @return array{resources: list<array<string, mixed>>}
     */
    public function handleResourcesList(Request $request): array
    {
        $this->enforceAnonymousAccessAndRateLimit($request);

        return [
            'resources' => [
                [
                    'uri' => 'qa://topics',
                    'name' => 'Public Topics',
                    'description' => 'Read-only list of public topics with stable IDs.',
                    'mimeType' => 'application/json',
                ],
            ],
        ];
    }

    /**
     * @return array{resourceTemplates: list<array<string, mixed>>}
     */
    public function handleResourceTemplatesList(Request $request): array
    {
        $this->enforceAnonymousAccessAndRateLimit($request);

        return [
            'resourceTemplates' => [
                [
                    'uriTemplate' => 'qa://questions/{id}',
                    'name' => 'Public Question',
                    'description' => 'Read-only public question document by stable ID or slug. Supports optional ?locale= tag.',
                    'mimeType' => 'application/json',
                ],
                [
                    'uriTemplate' => 'qa://questions/{id}/answers',
                    'name' => 'Public Answer Thread',
                    'description' => 'Read-only public answer thread and clarifications for a question. Supports optional ?locale= tag.',
                    'mimeType' => 'application/json',
                ],
            ],
        ];
    }

    /**
     * @return array{contents: list<array{uri: string, mimeType: string, text: string}>}
     */
    public function handleResourcesRead(McpJsonRpcRequest $rpc, Request $request): array
    {
        $this->enforceAnonymousAccessAndRateLimit($request);

        $uri = $rpc->params['uri'] ?? null;

        if (!is_string($uri) || trim($uri) === '') {
            throw new McpRpcException(McpProtocol::ERROR_INVALID_PARAMS, 'Resource read requires a non-empty string "uri".');
        }

        $uri = trim($uri);
        $parts = explode('?', $uri, 2);
        $baseUri = $parts[0];
        $explicitLocale = null;

        if (isset($parts[1])) {
            parse_str($parts[1], $query);
            if (isset($query['locale']) && is_string($query['locale'])) {
                $explicitLocale = $query['locale'];
            }
        }

        if ($baseUri === 'qa://topics') {
            $payload = $this->callListTopics($explicitLocale !== null ? ['locale' => $explicitLocale] : [], $request);
        } elseif (preg_match('#^qa://questions/([A-Za-z0-9._-]+)/answers$#', $baseUri, $matches) === 1) {
            $args = ['question_id' => $matches[1]];
            if ($explicitLocale !== null) {
                $args['locale'] = $explicitLocale;
            }
            $payload = $this->callGetAnswerThread($args, $request);
        } elseif (preg_match('#^qa://questions/([A-Za-z0-9._-]+)$#', $baseUri, $matches) === 1) {
            $args = ['id' => $matches[1]];
            if ($explicitLocale !== null) {
                $args['locale'] = $explicitLocale;
            }
            $payload = $this->callGetQuestion($args, $request);
        } else {
            throw new McpRpcException(
                McpProtocol::ERROR_RESOURCE_NOT_FOUND,
                sprintf('Unsupported or unknown resource URI "%s".', $uri),
            );
        }

        return [
            'contents' => [
                [
                    'uri' => $uri,
                    'mimeType' => 'application/json',
                    'text' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callSearchQuestions(array $arguments, Request $request): array
    {
        $query = $this->requireNonEmptyString($arguments, 'query', 200);
        $explicitLocale = $this->optionalString($arguments, 'locale');
        $limit = $this->boundedInt($arguments, 'limit', self::DEFAULT_SEARCH_LIMIT, 1, self::MAX_SEARCH_LIMIT);

        $localeInfo = $this->localeContext->resolve($explicitLocale, $request);

        $this->authorizeToolCall(
            request: $request,
            toolName: self::TOOL_SEARCH_QUESTIONS,
            ability: 'mcp.tool.search_questions',
            resource: 'question',
            targetType: 'question_search',
            targetId: $query,
        );

        $records = $this->dataSource->searchQuestions($query, $localeInfo['resolvedLocale'], $limit);

        $items = [];
        foreach ($records as $record) {
            if (!$record->visibility->isPublic()) {
                continue;
            }

            $items[] = $this->serializeQuestion($record, $localeInfo);
        }

        return [
            'tool' => self::TOOL_SEARCH_QUESTIONS,
            'untrustedDataNotice' => McpUntrustedContent::NOTICE,
            'locale' => $localeInfo,
            'query' => $query,
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callGetQuestion(array $arguments, Request $request): array
    {
        $id = $this->requireNonEmptyString($arguments, 'id', 128);
        $explicitLocale = $this->optionalString($arguments, 'locale');

        $localeInfo = $this->localeContext->resolve($explicitLocale, $request);
        $record = $this->dataSource->findQuestion($id, $localeInfo['resolvedLocale']);

        $this->authorizeToolCall(
            request: $request,
            toolName: self::TOOL_GET_QUESTION,
            ability: 'mcp.tool.get_question',
            resource: $record ?? $id,
            targetType: 'question',
            targetId: $record !== null ? $record->id : $id,
        );

        if ($record === null || !$record->visibility->isPublic()) {
            throw new McpRpcException(
                McpProtocol::ERROR_RESOURCE_NOT_FOUND,
                sprintf('Public question "%s" was not found.', $id),
            );
        }

        return [
            'tool' => self::TOOL_GET_QUESTION,
            'untrustedDataNotice' => McpUntrustedContent::NOTICE,
            'locale' => $this->localeContext->discloseForContent(
                $localeInfo,
                $record->locale,
                $record->translationStatus,
            ),
            'question' => $this->serializeQuestion($record, $localeInfo),
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callGetAnswerThread(array $arguments, Request $request): array
    {
        $questionId = $this->requireNonEmptyString($arguments, 'question_id', 128);
        $explicitLocale = $this->optionalString($arguments, 'locale');

        $localeInfo = $this->localeContext->resolve($explicitLocale, $request);
        $question = $this->dataSource->findQuestion($questionId, $localeInfo['resolvedLocale']);

        $this->authorizeToolCall(
            request: $request,
            toolName: self::TOOL_GET_ANSWER_THREAD,
            ability: 'mcp.tool.get_answer_thread',
            resource: $question ?? $questionId,
            targetType: 'answer_thread',
            targetId: $question !== null ? $question->id : $questionId,
        );

        if ($question === null || !$question->visibility->isPublic()) {
            throw new McpRpcException(
                McpProtocol::ERROR_RESOURCE_NOT_FOUND,
                sprintf('Public question "%s" was not found.', $questionId),
            );
        }

        $answers = [];
        foreach ($this->dataSource->findAnswerThread($question->id, $localeInfo['resolvedLocale']) as $answer) {
            if (!$answer->visibility->isPublic()) {
                continue;
            }

            $clarifications = [];
            foreach ($answer->clarifications as $clarification) {
                if (!$clarification['visibility']->isPublic()) {
                    continue;
                }

                $clarifications[] = [
                    'id' => $clarification['id'],
                    'author' => McpUntrustedContent::wrap($clarification['authorName'], 'user_profile'),
                    'body' => McpUntrustedContent::wrap($clarification['body'], 'user_clarification'),
                    'updatedAt' => $clarification['updatedAt'],
                ];
            }

            $answers[] = [
                'id' => $answer->id,
                'questionId' => $answer->questionId,
                'accepted' => $answer->accepted,
                'updatedAt' => $answer->updatedAt,
                'locale' => $this->localeContext->discloseForContent(
                    $localeInfo,
                    $answer->locale,
                    $answer->translationStatus,
                ),
                'author' => McpUntrustedContent::wrap($answer->authorName, 'user_profile'),
                'body' => McpUntrustedContent::wrap($answer->body, 'user_answer'),
                'clarifications' => $clarifications,
            ];
        }

        return [
            'tool' => self::TOOL_GET_ANSWER_THREAD,
            'untrustedDataNotice' => McpUntrustedContent::NOTICE,
            'questionId' => $question->id,
            'questionUri' => 'qa://questions/' . $question->id,
            'locale' => $this->localeContext->discloseForContent(
                $localeInfo,
                $question->locale,
                $question->translationStatus,
            ),
            'count' => count($answers),
            'answers' => $answers,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callListTopics(array $arguments, Request $request): array
    {
        $explicitLocale = $this->optionalString($arguments, 'locale');
        $limit = $this->boundedInt($arguments, 'limit', self::DEFAULT_TOPIC_LIMIT, 1, self::MAX_TOPIC_LIMIT);

        $localeInfo = $this->localeContext->resolve($explicitLocale, $request);

        $this->authorizeToolCall(
            request: $request,
            toolName: self::TOOL_LIST_TOPICS,
            ability: 'mcp.tool.list_topics',
            resource: 'topic',
            targetType: 'topic',
            targetId: '*',
        );

        $records = $this->dataSource->listTopics($localeInfo['resolvedLocale'], $limit);

        $topics = [];
        foreach ($records as $topic) {
            if (!$topic->visibility->isPublic()) {
                continue;
            }

            $topics[] = [
                'id' => $topic->id,
                'slug' => $topic->slug,
                'uri' => 'qa://topics',
                'questionCount' => $topic->questionCount,
                'locale' => $this->localeContext->discloseForContent(
                    $localeInfo,
                    $topic->locale,
                    $topic->translationStatus,
                ),
                'name' => McpUntrustedContent::wrap($topic->name, 'user_topic'),
                'description' => McpUntrustedContent::wrap($topic->description, 'user_topic'),
            ];
        }

        return [
            'tool' => self::TOOL_LIST_TOPICS,
            'untrustedDataNotice' => McpUntrustedContent::NOTICE,
            'locale' => $localeInfo,
            'count' => count($topics),
            'topics' => $topics,
        ];
    }

    /**
     * @param array{
     *     requestedLocale: ?string,
     *     resolvedLocale: string,
     *     usedFallback: bool,
     *     fallbackFrom: ?string,
     *     fallbackChain: list<string>,
     *     translationStatus: string
     * } $localeInfo
     * @return array<string, mixed>
     */
    private function serializeQuestion(McpQuestionRecord $record, array $localeInfo): array
    {
        return [
            'id' => $record->id,
            'slug' => $record->slug,
            'uri' => 'qa://questions/' . $record->id,
            'answersUri' => 'qa://questions/' . $record->id . '/answers',
            'topics' => $record->topics,
            'publishedLocales' => $record->publishedLocales,
            'answerCount' => $record->answerCount,
            'updatedAt' => $record->updatedAt,
            'locale' => $this->localeContext->discloseForContent(
                $localeInfo,
                $record->locale,
                $record->translationStatus,
            ),
            'author' => McpUntrustedContent::wrap($record->authorName, 'user_profile'),
            'title' => McpUntrustedContent::wrap($record->title, 'user_question'),
            'body' => McpUntrustedContent::wrap($record->body, 'user_question'),
        ];
    }

    private function authorizeToolCall(
        Request $request,
        string $toolName,
        string $ability,
        object|string $resource,
        string $targetType,
        string $targetId,
    ): void {
        if ($this->authorizationGuard === null) {
            return;
        }

        $this->authorizationGuard->authorizeAndAudit(
            request: $request,
            toolName: $toolName,
            requiredScope: McpAuthorizationGuard::SCOPE_READ,
            ability: $ability,
            resource: $resource,
            targetType: $targetType,
            targetId: $targetId,
            requireToken: !$this->allowAnonymous,
        );
    }

    private function enforceAnonymousAccessAndRateLimit(Request $request): void
    {
        $actor = $request->attribute('actor');
        $authHeader = $request->header('authorization');
        $isAnonymous = !($actor instanceof Actor && $actor->isAuthenticated())
            && ($authHeader === null || trim($authHeader) === '');

        if (!$isAnonymous) {
            return;
        }

        if (!$this->allowAnonymous) {
            throw new McpRpcException(
                McpProtocol::ERROR_FORBIDDEN,
                'Anonymous MCP access is disabled on this site.',
                403,
            );
        }

        $clientIp = $request->attribute('client_ip');
        $clientKey = is_string($clientIp) && trim($clientIp) !== '' ? trim($clientIp) : 'anonymous';
        $result = $this->rateLimiter->hit(
            'mcp:anon:' . $clientKey,
            $this->anonymousMaxRequests,
            $this->anonymousWindowSeconds,
        );

        if (!$result['allowed']) {
            $retryAfter = max(1, $result['retryAfterSeconds']);

            throw new McpRpcException(
                McpProtocol::ERROR_RATE_LIMITED,
                'Anonymous MCP rate limit exceeded. Retry later.',
                429,
                ['Retry-After' => (string) $retryAfter],
            );
        }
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

    /**
     * @param array<string, mixed> $arguments
     */
    private function optionalString(array $arguments, string $key): ?string
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return null;
        }

        if (!is_string($arguments[$key])) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Parameter "%s" must be a string.', $key),
            );
        }

        return $arguments[$key];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function boundedInt(array $arguments, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return $default;
        }

        if (!is_int($arguments[$key])) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Parameter "%s" must be an integer.', $key),
            );
        }

        $val = $arguments[$key];

        if ($val < $min || $val > $max) {
            throw new McpRpcException(
                McpProtocol::ERROR_INVALID_PARAMS,
                sprintf('Parameter "%s" must be between %d and %d.', $key, $min, $max),
            );
        }

        return $val;
    }
}
