<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Enforces hashed bearer-token authentication, per-endpoint scope checks, and server-side
 * object-level authorization on /api/v1 routes, emitting RFC 9457 problem documents (API-002).
 */
final class ApiScopeAndAuthMiddleware implements Middleware
{
    /**
     * @var (callable(ApiRouteDefinition, array<string, string>): (object|string))|null
     */
    private $resourceResolver;

    /**
     * @param (callable(ApiRouteDefinition, array<string, string>): (object|string))|null $resourceResolver
     */
    public function __construct(
        private readonly ApiTokenService $tokens,
        private readonly Authorizer $authorizer,
        ?callable $resourceResolver = null,
    ) {
        $this->resourceResolver = $resourceResolver;
    }

    public function process(Request $request, callable $next): Response
    {
        $matched = ApiV1RouteRegistry::match($request->method, $request->path);

        if ($matched === null) {
            return (new ProblemDocument(
                type: 'urn:question-answer:problem:not-found',
                title: 'Not Found',
                status: 404,
                detail: 'No /api/v1 route matches this request.',
                instance: $request->path,
            ))->toResponse();
        }

        $route = $matched['route'];
        $params = $matched['params'];
        $bearer = $this->extractBearerToken($request);

        try {
            $tokenRecord = $this->tokens->authenticate($bearer ?? '', $request->path);
        } catch (ApiProblemException $e) {
            return $e->problem->toResponse($e->headers);
        }

        if (!$tokenRecord->hasScope($route->requiredScope)) {
            return (new ProblemDocument(
                type: 'urn:question-answer:problem:insufficient-scope',
                title: 'Forbidden',
                status: 403,
                detail: sprintf('Token lacks required scope "%s".', $route->requiredScope),
                instance: $request->path,
                extensions: ['required_scope' => $route->requiredScope],
            ))->toResponse([
                'WWW-Authenticate' => sprintf('Bearer error="insufficient_scope", scope="%s"', $route->requiredScope),
            ]);
        }

        $actor = new Actor(
            userId: $tokenRecord->userId,
            state: Actor::STATE_AUTHENTICATED,
            roles: $tokenRecord->roles,
            tokenScopes: $tokenRecord->scopes,
        );

        $resource = $this->resourceResolver !== null
            ? ($this->resourceResolver)($route, $params)
            : $request->path;

        if (!$this->authorizer->allows($actor, $route->operationId, $resource)) {
            return (new ProblemDocument(
                type: 'urn:question-answer:problem:forbidden',
                title: 'Forbidden',
                status: 403,
                detail: 'Actor is not authorized to perform this operation on the requested resource.',
                instance: $request->path,
            ))->toResponse();
        }

        $enriched = $request
            ->withAttribute('actor', $actor)
            ->withAttribute('api_route', $route);

        return $next($enriched);
    }

    private function extractBearerToken(Request $request): ?string
    {
        $header = $request->header('authorization');

        if ($header === null || !str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $token = trim(substr($header, 7));

        return $token === '' ? null : $token;
    }
}
