<?php

declare(strict_types=1);

/**
 * Server-rendered admin integrations view: Extensions, API Tokens, AI Providers, and MCP Access (ADMIN-007).
 *
 * Newly issued tokens are rendered strictly once when $newlyIssuedToken is present;
 * stored AI provider keys always render with an empty value attribute and autocomplete="new-password".
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var array{
 *     extensions: list<array{id: string, name: string, version: string, enabled: bool, safeMode: bool}>,
 *     apiTokens: list<\QuestionAnswer\Modules\Admin\AdminTokenRecord>,
 *     mcpTokens: list<\QuestionAnswer\Modules\Admin\AdminTokenRecord>,
 *     ai: array{enabled: bool, provider: string, endpoint: string, model: string, monthlyCapUsd: float, hasApiKey: bool},
 *     mcp: array{enabled: bool, allowAnonymousRead: bool, allowOutboundClient: bool, rateLimitPerMinute: int}
 * } $view
 * @var ?\QuestionAnswer\Modules\Admin\AdminIssuedToken $newlyIssuedToken
 * @var string $csrfToken
 */
?>
<section aria-labelledby="qa-admin-integrations-heading">
<h1 id="qa-admin-integrations-heading">Extensions, API Tokens, AI Providers &amp; MCP Access</h1>

<?php if ($newlyIssuedToken !== null) : ?>
<aside role="status" aria-live="polite" data-one-time-token="true">
<h2>Copy your new <?= $e->html(strtoupper($newlyIssuedToken->record->kind)) ?> token now</h2>
<p>This secret is shown only once and is stored exclusively as a cryptographic hash.</p>
<code><?= $e->html($newlyIssuedToken->plainTextToken) ?></code>
</aside>
<?php endif; ?>

<section aria-labelledby="qa-ext-heading">
<h2 id="qa-ext-heading">Extensions</h2>
<?php if ($view['extensions'] === []) : ?>
<p>No extensions installed.</p>
<?php else : ?>
<ul>
<?php foreach ($view['extensions'] as $ext) : ?>
<li>
<strong><?= $e->html($ext['name']) ?></strong> (<?= $e->html($ext['version']) ?>) —
<?= $e->html($ext['enabled'] ? 'Enabled' : 'Disabled') ?>
<form method="post" action="/admin/extensions">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<input type="hidden" name="extension_id" value="<?= $e->attr($ext['id']) ?>">
<input type="hidden" name="enabled" value="<?= $e->attr($ext['enabled'] ? '0' : '1') ?>">
<button type="submit"><?= $e->html($ext['enabled'] ? 'Disable' : 'Enable') ?></button>
</form>
</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</section>

<section aria-labelledby="qa-tokens-heading">
<h2 id="qa-tokens-heading">API &amp; MCP Tokens</h2>
<form method="post" action="/admin/api-tokens">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<label for="qa-token-kind">Token type</label>
<select id="qa-token-kind" name="kind">
<option value="api">REST API</option>
<option value="mcp">MCP</option>
</select>
<label for="qa-token-label">Label</label>
<input id="qa-token-label" name="label" type="text" required maxlength="100">
<button type="submit">Issue token</button>
</form>
<ul>
<?php foreach (array_merge($view['apiTokens'], $view['mcpTokens']) as $token) : ?>
<li>
<span><?= $e->html($token->label) ?></span> (<?= $e->html($token->kind) ?>) —
<span><?= $e->html($token->isRevoked() ? 'Revoked' : 'Active') ?></span>
<?php if (!$token->isRevoked()) : ?>
<form method="post" action="/admin/api-tokens/revoke">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<input type="hidden" name="token_id" value="<?= $e->attr($token->tokenId) ?>">
<button type="submit">Revoke</button>
</form>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ul>
</section>

<section aria-labelledby="qa-ai-heading">
<h2 id="qa-ai-heading">AI Providers</h2>
<form method="post" action="/admin/ai">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<label for="qa-ai-endpoint">HTTPS endpoint</label>
<input id="qa-ai-endpoint" name="endpoint" type="url" value="<?= $e->attr($view['ai']['endpoint']) ?>">
<label for="qa-ai-model">Model</label>
<input id="qa-ai-model" name="model" type="text" value="<?= $e->attr($view['ai']['model']) ?>">
<label for="qa-ai-api-key">API key (<?= $e->html($view['ai']['hasApiKey'] ? 'Configured — leave blank to keep' : 'Not set') ?>)</label>
<input id="qa-ai-api-key" name="api_key" type="password" value="" autocomplete="new-password">
<button type="submit">Save AI settings</button>
</form>
</section>

<section aria-labelledby="qa-mcp-heading">
<h2 id="qa-mcp-heading">MCP Access</h2>
<form method="post" action="/admin/mcp">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<label for="qa-mcp-rate">Anonymous rate limit / min</label>
<input id="qa-mcp-rate" name="rate_limit_per_minute" type="number" min="1" max="600" value="<?= $e->attr((string) $view['mcp']['rateLimitPerMinute']) ?>">
<button type="submit">Save MCP settings</button>
</form>
</section>
</section>
