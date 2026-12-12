<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

/**
 * The names audit rows are written under.
 *
 * Constants rather than string literals at each call site: an audit trail whose action names drift
 * ("login.failed", "login_failure", "LoginFailed") cannot be queried, and a trail nobody can query
 * answers nobody's question.
 */
final class AuditActions
{
    public const LOGIN_SUCCEEDED = 'auth.login.succeeded';
    public const LOGIN_FAILED = 'auth.login.failed';
    public const LOGOUT = 'auth.logout';
    public const MFA_ENROLLED = 'auth.mfa.enrolled';
    public const MFA_SUCCEEDED = 'auth.mfa.succeeded';
    public const MFA_FAILED = 'auth.mfa.failed';
    public const PASSWORD_CHANGED = 'auth.password.changed';
    public const RECOVERY_CODE_USED = 'auth.recovery.used';

    public const AUTHORIZATION_DENIED = 'authz.denied';
    public const PERMISSION_CHANGED = 'admin.permission.changed';
    public const ROLE_ASSIGNED = 'admin.role.assigned';
    public const USER_DISABLED = 'admin.user.disabled';
    public const SETTINGS_CHANGED = 'admin.settings.changed';

    /**
     * Every action the application writes, so a test can assert the set rather than a sample.
     *
     * @var list<string>
     */
    public const ALL = [
        self::LOGIN_SUCCEEDED,
        self::LOGIN_FAILED,
        self::LOGOUT,
        self::MFA_ENROLLED,
        self::MFA_SUCCEEDED,
        self::MFA_FAILED,
        self::PASSWORD_CHANGED,
        self::RECOVERY_CODE_USED,
        self::AUTHORIZATION_DENIED,
        self::PERMISSION_CHANGED,
        self::ROLE_ASSIGNED,
        self::USER_DISABLED,
        self::SETTINGS_CHANGED,
    ];
}
