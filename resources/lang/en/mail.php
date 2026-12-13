<?php

declare(strict_types=1);

/**
 * Transactional email message catalogue (English, ICU MessageFormat).
 * Rendered in the recipient's stored locale. See docs/MAIL.md and docs/I18N.md.
 */
return [
    'mail.verify_email.subject' => 'Verify your email address',
    'mail.verify_email.text' => "Hello {name},\n\nConfirm your email address by opening this link within {minutes} minutes:\n\n{link}\n\nIf you did not create an account, ignore this message.\n",
    'mail.verify_email.html' => '<p>Hello {name},</p><p>Confirm your email address by opening this link within {minutes} minutes:</p><p><a href="{link}">Confirm your email</a></p><p>If you did not create an account, ignore this message.</p>',
    'mail.password_reset.subject' => 'Reset your password',
    'mail.password_reset.text' => "Hello {name},\n\nUse this link within {minutes} minutes to choose a new password:\n\n{link}\n\nIf you did not ask for a reset, your password has not changed.\n",
    'mail.password_reset.html' => '<p>Hello {name},</p><p>Use this link within {minutes} minutes to choose a new password:</p><p><a href="{link}">Choose a new password</a></p><p>If you did not ask for a reset, your password has not changed.</p>',
    'mail.email_change.subject' => 'Confirm your new email address',
    'mail.email_change.text' => "Hello {name},\n\nConfirm {email} as your new address within {minutes} minutes:\n\n{link}\n\nIf you did not ask for this change, ignore this message.\n",
    'mail.email_change.html' => '<p>Hello {name},</p><p>Confirm {email} as your new address within {minutes} minutes:</p><p><a href="{link}">Confirm the new address</a></p><p>If you did not ask for this change, ignore this message.</p>',
    'mail.security_alert.text' => "Hello {name},\n\n{event} on your account at {time}.\n\nIf this was not you, reset your password and contact an administrator.\n",
    'mail.security_alert.html' => '<p>Hello {name},</p><p>{event} on your account at {time}.</p><p>If this was not you, reset your password and contact an administrator.</p>',
    'mail.security_alert.subject' => 'Security alert for your account',
    'mail.security_alert.recovery_used' => 'A single-use recovery code was used to sign in to your account.',
    'mail.security_alert.passkey_clone' => 'A passkey sign-in was blocked due to a suspicious signature counter.',
];
