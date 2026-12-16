<?php

declare(strict_types=1);

/**
 * Server-rendered admin users, roles, and permissions management view (ADMIN-003).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var list<\QuestionAnswer\Modules\Admin\AdminUserRecord> $users
 * @var string $updateAction
 * @var string $csrfToken
 */
?>
<section aria-labelledby="qa-admin-users-heading">
<h1 id="qa-admin-users-heading">Users, Roles &amp; Permissions</h1>
<table>
<thead>
<tr><th>User</th><th>Handle</th><th>Roles</th><th>Status</th><th>Update Role</th></tr>
</thead>
<tbody>
<?php foreach ($users as $user) : ?>
<tr>
<td><?= $e->html($user->displayName) ?></td>
<td><?= $e->html($user->handle) ?></td>
<td><?= $e->html(implode(', ', $user->roles)) ?></td>
<td><?= $e->html($user->active ? 'Active' : 'Suspended') ?></td>
<td>
<form method="post" action="<?= $e->url($updateAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<input type="hidden" name="user_id" value="<?= $e->attr($user->userId) ?>">
<select name="role" aria-label="Role for <?= $e->attr($user->handle) ?>">
<option value="member"<?php if (in_array('member', $user->roles, true)) : ?> selected<?php endif; ?>>Member</option>
<option value="moderator"<?php if (in_array('moderator', $user->roles, true)) : ?> selected<?php endif; ?>>Moderator</option>
<option value="editor"<?php if (in_array('editor', $user->roles, true)) : ?> selected<?php endif; ?>>Editor</option>
<option value="admin"<?php if (in_array('admin', $user->roles, true)) : ?> selected<?php endif; ?>>Administrator</option>
</select>
<button type="submit">Save</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</section>
