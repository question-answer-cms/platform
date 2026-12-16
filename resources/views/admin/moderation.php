<?php

declare(strict_types=1);

/**
 * Server-rendered admin content and moderation view (ADMIN-002).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var list<\QuestionAnswer\Modules\Admin\ModerationContentItem> $items
 * @var string $filterAction
 * @var string $bulkAction
 * @var string $csrfToken
 * @var string $query
 */
?>
<section aria-labelledby="qa-admin-moderation-heading">
<h1 id="qa-admin-moderation-heading">Content &amp; Moderation</h1>
<form method="get" action="<?= $e->url($filterAction) ?>">
<label for="qa-mod-q">Search</label>
<input id="qa-mod-q" type="search" name="q" value="<?= $e->attr($query) ?>">
<button type="submit">Filter</button>
</form>
<form method="post" action="<?= $e->url($bulkAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<table>
<thead>
<tr><th>Select</th><th>Title</th><th>Type</th><th>Author</th><th>Visibility</th><th>Locale</th></tr>
</thead>
<tbody>
<?php foreach ($items as $item) : ?>
<tr>
<td><input type="checkbox" name="ids[]" value="<?= $e->attr($item->id) ?>" aria-label="Select <?= $e->attr($item->title) ?>"></td>
<td><?= $e->html($item->title) ?></td>
<td><?= $e->html($item->type) ?></td>
<td><?= $e->html($item->authorId) ?></td>
<td><?= $e->html($item->visibility->value) ?></td>
<td><?= $e->html($item->locale) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<fieldset>
<legend>Bulk moderation</legend>
<label for="qa-bulk-action">Action</label>
<select id="qa-bulk-action" name="action">
<option value="hide">Hide (step-up required)</option>
<option value="restore">Restore</option>
<option value="delete">Delete (step-up required)</option>
</select>
<label for="qa-bulk-reason">Reason</label>
<input id="qa-bulk-reason" type="text" name="reason" required>
<label><input type="checkbox" name="confirmed" value="1"> I confirm this bulk moderation action</label>
<button type="submit">Apply</button>
</fieldset>
</form>
</section>
