<?php

declare(strict_types=1);

/**
 * Server-rendered admin privacy requests and maintenance controls view (ADMIN-006).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var list<\QuestionAnswer\Modules\Admin\PrivacyRequestRecord> $requests
 * @var \QuestionAnswer\Modules\Admin\MaintenanceState $maintenance
 * @var string $privacyAction
 * @var string $maintenanceAction
 * @var string $cacheAction
 * @var string $jobRetryAction
 * @var string $csrfToken
 */
?>
<section aria-labelledby="qa-admin-privacy-heading">
<h1 id="qa-admin-privacy-heading">Privacy &amp; Maintenance</h1>
<h2>Privacy Requests</h2>
<table>
<thead>
<tr><th>ID</th><th>User</th><th>Type</th><th>Status</th><th>Action</th></tr>
</thead>
<tbody>
<?php foreach ($requests as $req) : ?>
<tr>
<td><?= $e->html($req->id) ?></td>
<td><?= $e->html($req->userId) ?></td>
<td><?= $e->html($req->type) ?></td>
<td><?= $e->html($req->status) ?></td>
<td>
<form method="post" action="<?= $e->url($privacyAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<input type="hidden" name="request_id" value="<?= $e->attr($req->id) ?>">
<button type="submit">Process <?= $e->html($req->type) ?></button>
</form>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<h2>Maintenance Mode</h2>
<form method="post" action="<?= $e->url($maintenanceAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<label><input type="checkbox" name="enabled" value="1"<?php if ($maintenance->enabled) : ?> checked<?php endif; ?>> Enable maintenance mode (503)</label>
<label for="qa-retry-after">Retry-After (seconds)</label>
<input id="qa-retry-after" type="number" name="retry_after" min="60" max="86400" value="<?= $e->attr((string) $maintenance->retryAfterSeconds) ?>">
<label for="qa-maint-message">Message</label>
<input id="qa-maint-message" type="text" name="message" value="<?= $e->attr($maintenance->message) ?>">
<button type="submit">Save maintenance mode</button>
</form>
<h2>Cache Tag Invalidation</h2>
<form method="post" action="<?= $e->url($cacheAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<label for="qa-cache-tags">Tags (comma-separated)</label>
<input id="qa-cache-tags" type="text" name="tags" required>
<button type="submit">Invalidate tags</button>
</form>
<h2>Retry Failed Job</h2>
<form method="post" action="<?= $e->url($jobRetryAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<label for="qa-job-id">Job ID</label>
<input id="qa-job-id" type="text" name="job_id" required>
<button type="submit">Retry job</button>
</form>
</section>
