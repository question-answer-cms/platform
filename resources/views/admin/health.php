<?php

declare(strict_types=1);

/**
 * Server-rendered admin system health page (ADMIN-005).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var \QuestionAnswer\Modules\Admin\SystemHealthSnapshot $health
 */
?>
<section aria-labelledby="qa-admin-health-heading">
<h1 id="qa-admin-health-heading">System Health</h1>
<dl class="qa-health-summary">
<dt>PHP Version</dt>
<dd><?= $e->html($health->phpVersion) ?></dd>
<dt>Cache Driver</dt>
<dd><?= $e->html($health->cacheDriver) ?> (<?= $e->html($health->cacheOperational ? 'Operational' : 'Degraded') ?>)</dd>
<dt>Queue</dt>
<dd><?= $e->html((string) $health->queuedJobs) ?> queued / <?= $e->html((string) $health->failedJobs) ?> failed</dd>
<dt>Job Runner</dt>
<dd><?= $e->html($health->jobRunnerMode) ?><?php if ($health->jobRunnerLastRunAt !== null) : ?> (last run: <?= $e->html($health->jobRunnerLastRunAt) ?>)<?php endif; ?></dd>
<dt>Storage &amp; Disk</dt>
<dd><?= $e->html($health->storageWritable ? 'Writable' : 'Read-only') ?> — <?= $e->html((string) $health->diskFreeBytes) ?> / <?= $e->html((string) $health->diskTotalBytes) ?> bytes free</dd>
</dl>
<h2>PHP Extensions</h2>
<table>
<thead>
<tr><th>Extension</th><th>Status</th></tr>
</thead>
<tbody>
<?php foreach ($health->extensions as $name => $loaded) : ?>
<tr>
<td><?= $e->html($name) ?></td>
<td><?= $e->html($loaded ? 'Loaded' : 'Missing') ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</section>
