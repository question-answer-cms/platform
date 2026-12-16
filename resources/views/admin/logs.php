<?php

declare(strict_types=1);

/**
 * Server-rendered admin redacted log viewer (ADMIN-005, SEC-D-01).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var list<\QuestionAnswer\Modules\Admin\RedactedLogEntry> $entries
 * @var string $filterAction
 * @var string $selectedLevel
 * @var string $selectedChannel
 * @var string $searchQuery
 */
?>
<section aria-labelledby="qa-admin-logs-heading">
<h1 id="qa-admin-logs-heading">System Logs (Redacted)</h1>
<form method="get" action="<?= $e->url($filterAction) ?>">
<label for="qa-log-level">Level</label>
<select id="qa-log-level" name="level">
<option value="">All</option>
<option value="debug"<?php if ($selectedLevel === 'debug') : ?> selected<?php endif; ?>>Debug</option>
<option value="info"<?php if ($selectedLevel === 'info') : ?> selected<?php endif; ?>>Info</option>
<option value="warning"<?php if ($selectedLevel === 'warning') : ?> selected<?php endif; ?>>Warning</option>
<option value="error"<?php if ($selectedLevel === 'error') : ?> selected<?php endif; ?>>Error</option>
<option value="critical"<?php if ($selectedLevel === 'critical') : ?> selected<?php endif; ?>>Critical</option>
</select>
<label for="qa-log-channel">Channel</label>
<input id="qa-log-channel" name="channel" type="text" value="<?= $e->attr($selectedChannel) ?>">
<label for="qa-log-search">Search</label>
<input id="qa-log-search" name="q" type="search" value="<?= $e->attr($searchQuery) ?>">
<button type="submit">Filter</button>
</form>
<?php if ($entries === []) : ?>
<p role="status">No matching log entries.</p>
<?php else : ?>
<table>
<thead>
<tr><th>Timestamp</th><th>Level</th><th>Channel</th><th>Message</th></tr>
</thead>
<tbody>
<?php foreach ($entries as $entry) : ?>
<tr>
<td><time datetime="<?= $e->attr($entry->timestamp) ?>"><?= $e->html($entry->timestamp) ?></time></td>
<td><?= $e->html($entry->level) ?></td>
<td><?= $e->html($entry->channel) ?></td>
<td><?= $e->html($entry->message) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
</section>
