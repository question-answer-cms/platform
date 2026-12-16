<?php

declare(strict_types=1);

/**
 * Server-rendered admin settings & appearance form (ADMIN-004).
 *
 * Write-only secret fields always render with an empty value attribute and
 * autocomplete="new-password" so stored secrets are never echoed into HTML.
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var \QuestionAnswer\Modules\Admin\SiteSettingsView $settings
 * @var string $formAction
 * @var string $csrfToken
 */
?>
<section aria-labelledby="qa-admin-settings-heading">
<h1 id="qa-admin-settings-heading">Site Settings &amp; Appearance</h1>
<form method="post" action="<?= $e->url($formAction) ?>">
<input type="hidden" name="_csrf" value="<?= $e->attr($csrfToken) ?>">
<fieldset>
<legend>General &amp; Locales</legend>
<label for="qa-site-name">Site name</label>
<input id="qa-site-name" name="site_name" type="text" required maxlength="120" value="<?= $e->attr($settings->siteName) ?>">
<label for="qa-default-locale">Default locale</label>
<select id="qa-default-locale" name="default_locale">
<?php foreach ($settings->enabledLocales as $loc) : ?>
<option value="<?= $e->attr($loc) ?>"<?php if ($loc === $settings->defaultLocale) : ?> selected<?php endif; ?>><?= $e->html($loc) ?></option>
<?php endforeach; ?>
</select>
<label for="qa-registration-mode">Registration</label>
<select id="qa-registration-mode" name="registration_mode">
<option value="open"<?php if ($settings->registrationMode === 'open') : ?> selected<?php endif; ?>>Open</option>
<option value="moderated"<?php if ($settings->registrationMode === 'moderated') : ?> selected<?php endif; ?>>Moderated</option>
<option value="invite_only"<?php if ($settings->registrationMode === 'invite_only') : ?> selected<?php endif; ?>>Invite only</option>
<option value="closed"<?php if ($settings->registrationMode === 'closed') : ?> selected<?php endif; ?>>Closed</option>
</select>
</fieldset>
<fieldset>
<legend>Mail Transport &amp; Write-Only Secrets</legend>
<label for="qa-mail-transport">Transport</label>
<select id="qa-mail-transport" name="mail_transport">
<option value="smtp"<?php if ($settings->mailTransport === 'smtp') : ?> selected<?php endif; ?>>SMTP</option>
<option value="sendmail"<?php if ($settings->mailTransport === 'sendmail') : ?> selected<?php endif; ?>>Sendmail</option>
<option value="log"<?php if ($settings->mailTransport === 'log') : ?> selected<?php endif; ?>>Log only</option>
</select>
<label for="qa-mail-host">SMTP host</label>
<input id="qa-mail-host" name="mail_host" type="text" value="<?= $e->attr($settings->mailHost) ?>">
<label for="qa-mail-port">SMTP port</label>
<input id="qa-mail-port" name="mail_port" type="number" min="1" max="65535" value="<?= $e->attr((string) $settings->mailPort) ?>">
<label for="qa-mail-from">From address</label>
<input id="qa-mail-from" name="mail_from_address" type="email" required value="<?= $e->attr($settings->mailFromAddress) ?>">
<label for="qa-smtp-password">SMTP password (<?= $e->html($settings->hasSmtpPassword ? 'Configured — leave blank to keep' : 'Not set') ?>)</label>
<input id="qa-smtp-password" name="smtp_password" type="password" value="" autocomplete="new-password">
<label for="qa-dkim-key">DKIM private key (<?= $e->html($settings->hasDkimPrivateKey ? 'Configured — leave blank to keep' : 'Not set') ?>)</label>
<input id="qa-dkim-key" name="dkim_private_key" type="password" value="" autocomplete="new-password">
<label for="qa-ai-key">AI provider key (<?= $e->html($settings->hasAiProviderKey ? 'Configured — leave blank to keep' : 'Not set') ?>)</label>
<input id="qa-ai-key" name="ai_provider_key" type="password" value="" autocomplete="new-password">
</fieldset>
<fieldset>
<legend>Appearance</legend>
<label for="qa-theme">Default theme</label>
<select id="qa-theme" name="appearance_theme">
<option value="system"<?php if ($settings->appearanceTheme === 'system') : ?> selected<?php endif; ?>>System</option>
<option value="light"<?php if ($settings->appearanceTheme === 'light') : ?> selected<?php endif; ?>>Light</option>
<option value="dark"<?php if ($settings->appearanceTheme === 'dark') : ?> selected<?php endif; ?>>Dark</option>
</select>
<label for="qa-brand-accent">Brand accent</label>
<input id="qa-brand-accent" name="brand_accent_hex" type="text" pattern="^#[0-9a-fA-F]{6}$" value="<?= $e->attr($settings->brandAccentHex) ?>">
</fieldset>
<button type="submit">Save settings</button>
</form>
</section>
