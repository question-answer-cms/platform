<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use JsonException;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Versioned /api/v1 HTTP controller serving JSON resources with stable IDs (API-001).
 */
final class ApiV1Controller
{
    public function __construct(
        private readonly ApiV1DataSource $data,
        private readonly ApiV1JsonResponder $responder = new ApiV1JsonResponder(),
    ) {
    }

    public function handle(Request $request): Response
    {
        $matched = ApiV1RouteRegistry::match($request->method, $request->path);

        if ($matched === null) {
            return $this->responder->problem(404, 'Not Found', 'No /api/v1 route matches this request.');
        }

        $operation = $matched['route']->operationId;
        $params = $matched['params'];
        $locale = $this->queryString($request, 'locale');

        return match ($operation) {
            'listQuestions' => $this->responder->json(['data' => $this->data->listQuestions($locale)]),
            'getQuestion' => $this->resourceOrNotFound($this->data->findQuestion($params['id'] ?? ''), 'Question'),
            'createQuestion' => $this->handleCreate($request, fn (array $body): array => $this->data->createQuestion($body)),
            'updateQuestion' => $this->handleUpdate($request, $params['id'] ?? ''),
            'listAnswers' => $this->responder->json(['data' => $this->data->listAnswers($params['id'] ?? '')]),
            'createAnswer' => $this->handleCreate(
                $request,
                fn (array $body): array => $this->data->createAnswer($params['id'] ?? '', $body),
            ),
            'getAnswer' => $this->resourceOrNotFound($this->data->findAnswer($params['id'] ?? ''), 'Answer'),
            'listClarifications' => $this->responder->json(['data' => $this->data->listClarifications($params['id'] ?? '')]),
            'createClarification' => $this->handleCreate(
                $request,
                fn (array $body): array => $this->data->createClarification($params['id'] ?? '', $body),
            ),
            'listTopics' => $this->responder->json(['data' => $this->data->listTopics()]),
            'getTopic' => $this->resourceOrNotFound($this->data->findTopic($params['slug'] ?? ''), 'Topic'),
            'searchContent' => $this->responder->json([
                'data' => $this->data->search($this->queryString($request, 'q') ?? '', $locale),
            ]),
            default => $this->responder->problem(404, 'Not Found', 'Unknown operation.'),
        };
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function resourceOrNotFound(?array $record, string $label): Response
    {
        if ($record === null) {
            return $this->responder->problem(404, 'Not Found', sprintf('%s not found.', $label));
        }

        return $this->responder->json(['data' => $record]);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $creator
     */
    private function handleCreate(Request $request, callable $creator): Response
    {
        $payload = $this->decodeJsonObject($request->body);

        if ($payload === null) {
            return $this->responder->problem(400, 'Bad Request', 'Request body must be a valid JSON object.');
        }

        return $this->responder->json(['data' => $creator($payload)], 201);
    }

    private function handleUpdate(Request $request, string $id): Response
    {
        $payload = $this->decodeJsonObject($request->body);

        if ($payload === null) {
            return $this->responder->problem(400, 'Bad Request', 'Request body must be a valid JSON object.');
        }

        return $this->resourceOrNotFound($this->data->updateQuestion($id, $payload), 'Question');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonObject(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
