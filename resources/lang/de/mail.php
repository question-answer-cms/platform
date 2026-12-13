<?php

declare(strict_types=1);

/**
 * Transactional email message catalogue (German, ICU MessageFormat).
 * Rendered in the recipient's stored locale. See docs/MAIL.md and docs/I18N.md.
 */
return [
    'mail.verify_email.subject' => 'Bestätigen Sie Ihre E-Mail-Adresse',
    'mail.verify_email.text' => "Hallo {name},\n\nbestätigen Sie Ihre E-Mail-Adresse, indem Sie diesen Link innerhalb von {minutes} Minuten öffnen:\n\n{link}\n\nWenn Sie kein Konto erstellt haben, ignorieren Sie diese Nachricht.\n",
    'mail.verify_email.html' => '<p>Hallo {name},</p><p>bestätigen Sie Ihre E-Mail-Adresse, indem Sie diesen Link innerhalb von {minutes} Minuten öffnen:</p><p><a href="{link}">E-Mail-Adresse bestätigen</a></p><p>Wenn Sie kein Konto erstellt haben, ignorieren Sie diese Nachricht.</p>',
    'mail.password_reset.subject' => 'Passwort zurücksetzen',
    'mail.password_reset.text' => "Hallo {name},\n\nöffnen Sie diesen Link innerhalb von {minutes} Minuten, um ein neues Passwort zu wählen:\n\n{link}\n\nWenn Sie kein Zurücksetzen angefordert haben, wurde Ihr Passwort nicht geändert.\n",
    'mail.password_reset.html' => '<p>Hallo {name},</p><p>öffnen Sie diesen Link innerhalb von {minutes} Minuten, um ein neues Passwort zu wählen:</p><p><a href="{link}">Neues Passwort wählen</a></p><p>Wenn Sie kein Zurücksetzen angefordert haben, wurde Ihr Passwort nicht geändert.</p>',
    'mail.email_change.subject' => 'Bestätigen Sie Ihre neue E-Mail-Adresse',
    'mail.email_change.text' => "Hallo {name},\n\nbestätigen Sie {email} als Ihre neue Adresse innerhalb von {minutes} Minuten:\n\n{link}\n\nWenn Sie diese Änderung nicht angefordert haben, ignorieren Sie diese Nachricht.\n",
    'mail.email_change.html' => '<p>Hallo {name},</p><p>bestätigen Sie {email} als Ihre neue Adresse innerhalb von {minutes} Minuten:</p><p><a href="{link}">Neue Adresse bestätigen</a></p><p>Wenn Sie diese Änderung nicht angefordert haben, ignorieren Sie diese Nachricht.</p>',
    'mail.security_alert.subject' => 'Sicherheitshinweis für Ihr Konto',
    'mail.security_alert.text' => "Hallo {name},\n\n{event} in Ihrem Konto am {time}.\n\nWenn Sie das nicht waren, setzen Sie Ihr Passwort zurück und wenden Sie sich an einen Administrator.\n",
    'mail.security_alert.html' => '<p>Hallo {name},</p><p>{event} in Ihrem Konto am {time}.</p><p>Wenn Sie das nicht waren, setzen Sie Ihr Passwort zurück und wenden Sie sich an einen Administrator.</p>',
    'mail.security_alert.recovery_used' => 'Ein Einmal-Code wurde zur Anmeldung verwendet.',
    'mail.security_alert.passkey_clone' => 'Eine Passkey-Anmeldung wurde wegen eines auffälligen Signaturzählers blockiert.',
];