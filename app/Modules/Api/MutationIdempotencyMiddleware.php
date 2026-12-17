<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Enforces Idempotency-Key replay and conflict semantics for POST and PATCH mutations (API-004).
 *
 * - Keys are scoped by caller identity + HTTP method + normalized path so callers cannot
 *   observe or collide with another principal's cached mutation response.
 * - Replaying the same key with the same body within 24 hours returns the original response.
 * - Reusing the same key with a different body within 24 hours fails closed with HTTP 422.
 * - Keys expire after 24 hours (86,400 seconds).
 * - Transient 5xx responses are not cached so clients can safely retry.
 */
final class MutationIdempotencyMiddleware
{
    public const HEADER_NAME = 'Idempotency-Key';
    public const TTL_SECONDS = 86400;

    private const PROBLEM_INVALID_KEY = 'https://questionanswer.dev/problems/invalid-idempotency-key';
    private const PROBLEM_CONFLICT = 'https://questionanswer.dev/problems/idempotency-conflict';
    private const KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    public function __construct(
        private readonly IdempotencyStore $store,
    ) {
    }

    /**
     * @param callable(Request): Response $next
     */
    public function handle(
        Request $request,
        callable $next,
        ?int $now = null,
        ?string $actorScope = null,
    ): Response {
        $method = strtoupper($request->method);
        if ($method !== 'POST' && $method !== 'PATCH') {
            return $next($request);
        }

        $rawKey = $request->header(self::HEADER_NAME);
        if ($rawKey === null) {
            return $next($request);
        }

        $key = trim($rawKey);
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return (new ProblemDocument(
                type: self::PROBLEM_INVALID_KEY,
                title: 'Invalid Idempotency-Key',
                status: 400,
                detail: 'Idempotency-Key must be 8 to 128 ASCII characters matching [A-Za-z0-9._:-].',
            ))->toResponse();
        }

        $timestamp = $now ?? time();
        $scope = $this->resolveActorScope($request, $actorScope);
        $scopeKey = hash('sha256', $scope . "\0" . $method . "\0" . $request->path . "\0" . $key);
        $requestHash = hash('sha256', $method . "\0" . $request->path . "\0" . $request->body);

        $existing = $this->store->find($scopeKey);
        if ($existing !== null) {
            if (!$existing->isExpired($timestamp)) {
                if (hash_equals($existing->requestHash, $requestHash)) {
                    return $existing->toReplayResponse();
                }

                return (new ProblemDocument(
                    type: self::PROBLEM_CONFLICT,
                    title: 'Idempotency Key Conflict',
                    status: 422,
                    detail: 'Idempotency-Key was already used with a different request payload.',
                ))->toResponse();
            }

            $this->store->delete($scopeKey);
        }

        $response = $next($request);

        if ($response->status < 500) {
            $this->store->save(new IdempotencyRecord(
                scopeKey: $scopeKey,
                requestHash: $requestHash,
                status: $response->status,
                body: $response->body,
                headers: $response->headers,
                createdAt: $timestamp,
                expiresAt: $timestamp + self::TTL_SECONDS,
            ));
        }

        return $response;
    }

    private function resolveActorScope(Request $request, ?string $explicitScope): string
    {
        if ($explicitScope !== null && $explicitScope !== '') {
            return $explicitScope;
        }

        $actor = $request->attribute('actor');
        if ($actor instanceof Actor && $actor->userId !== null && $actor->userId !== '') {
            return 'user:' . $actor->userId;
        }

        return 'anonymous';
    }
}
