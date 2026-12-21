# ADR 0008: MCP Protocol Version, Streamable HTTP Transport, and Authorization Model

Status: accepted

## Context

QuestionAnswer CMS exposes an optional Model Context Protocol (MCP) server in v0.6 so external AI agents can search, read, and propose draft contributions using stable resource identifiers while preserving the shared-hosting baseline (PHP 8.5, Apache/Nginx + PHP-FPM, no persistent daemon, no Node, no Redis).

The MCP specification defines multiple transports (stdio, legacy HTTP+SSE, and Streamable HTTP). Running a persistent background worker or holding open long-lived SSE streams violates the shared-hosting baseline and exhausts PHP-FPM worker pools.

## Decision

1. **Pinned specification version:** Pin the MCP server to specification version **`2025-03-26`**. Unsupported protocol versions in `initialize` or in the `MCP-Protocol-Version` HTTP header are rejected fail-closed.
2. **Transport (Streamable HTTP, request-scoped):**
   - Serve MCP exclusively over **`POST /mcp`** within the standard synchronous PHP HTTP request lifecycle, returning `application/json; charset=utf-8` JSON-RPC 2.0 responses (and `202 Accepted` for notifications such as `notifications/initialized`).
   - Refuse `GET /mcp` SSE streams with `405 Method Not Allowed` (`Allow: POST`) so no persistent connection or background daemon is ever required on shared hosting.
   - Enforce `Content-Type: application/json`, bounded request bodies (1 MiB cap), and `Origin` allow-list validation when an `Origin` header is present (DNS-rebinding protection).
   - Emit `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`, and `MCP-Protocol-Version: 2025-03-26` on responses.
3. **Authorization model:**
   - **Anonymous access** (when enabled by administrators) is strictly read-only on `Visibility::PUBLIC` content and subject to rate limiting (`MCP-002`).
   - **Authenticated access** uses scoped, expiring bearer tokens stored exclusively as SHA-256 hashes (`API-002`, `MCP-003`).
   - Every tool and resource call runs server-side object-level authorization through `QuestionAnswer\Contracts\Auth\Authorizer` (`SEC-B-01`, `SEC-B-02`, `SEC-E-04`) and records an entry in `AuditLogger` with token ID, tool name, and outcome.
   - **Draft-only writes (`MCP-004`, `SEC-E-02`):** Scoped write tools may propose answers, clarifications, feedback, or translation drafts only; no MCP tool may publish content without human approval.
   - **Optional outbound MCP client (`MCP-005`, `SEC-E-05`):** Connects only to administrator-configured endpoints through `OutboundHttpClient` (`SEC-C-05` SSRF protections) and treats all remote tool output as untrusted data.

## Alternatives

- **stdio transport:** Requires spawning a persistent local subprocess; unusable for remote web clients on shared hosting.
- **Legacy HTTP+SSE (2024-11-05):** Requires holding open a long-lived `GET /sse` connection alongside `POST /messages` and shared session state across workers, which starves PHP-FPM on shared hosting.
- **WebSockets:** Requires a persistent daemon process outside PHP-FPM, violating the shared-hosting promise.

## Security and performance implications

- Request-scoped JSON-RPC 2.0 over `POST /mcp` keeps memory and connection lifetimes bounded to a single HTTP request.
- Origin validation defends against browser DNS-rebinding attacks against localhost/intranet MCP servers.
- Unifying token hashing, scopes, object-level `Authorizer`, and `AuditLogger` prevents MCP from becoming a privilege-escalation bypass around REST or web policies.

## Shared hosting implications

- Zero persistent processes, zero long-lived SSE/WebSocket connections, zero Node/Redis dependencies. Works identically on Apache/Nginx + PHP-FPM shared hosting.

## Compatibility and migration

- Future MCP specification revisions will be negotiated explicitly via `protocolVersion` in `initialize` and `MCP-Protocol-Version` headers, with `2025-03-26` as the baseline version.

## Consequences

- `app/Modules/Mcp/StreamableHttpTransport` implements JSON-RPC 2.0 initialization, capability negotiation, `ping`, and extensible method dispatch for `MCP-002`–`MCP-006`.
- Server-initiated push notifications over long-lived `GET /mcp` SSE streams are intentionally out of scope for shared hosting.

## Approval

Accepted for v0.6 (`MCP-001` / `T147`).
