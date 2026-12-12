<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Contracts\Security\TotpVerifier;
use RuntimeException;

/**
 * TOTP enrolment, verification and recovery codes.
 *
 * **Enrolment is two-phase.** The seed is written first and the credential is only marked confirmed
 * when the user proves one code. Skipping that step is the classic way an account gets locked out of
 * its own second factor by a mistyped secret.
 *
 * **The brute-force cost of a 6-digit code is bounded by the store, not by this class**: the replay
 * floor advances atomically, and the login gate ends the pending session after repeated failures.
 * Shape alone is not a defence.
 *
 * Recovery codes are shown once, stored as hashes, and consumed atomically — a second use of the
 * same code loses the race and is refused.
 */
final class MfaService
{
    public const RECOVERY_CODE_COUNT = 10;

    public function __construct(
        private readonly TotpVerifier $totp,
        private readonly MfaCredentialStore $store,
        private readonly SecretBox $box,
        private readonly string $issuer = 'Q&A CMS',
    ) {
    }

    /**
     * @return array{secret: string, uri: string}
     */
    public function beginEnrolment(string $userId, string $accountLabel): array
    {
        $secret = $this->totp->generateSecret();

        $this->store->saveEnrolment($userId, $this->box->encrypt($secret, $this->associatedData($userId)));

        return [
            'secret' => $secret,
            'uri' => $this->totp->provisioningUri($secret, $this->issuer, $accountLabel),
        ];
    }

    /**
     * Confirm enrolment with one code and mint the recovery codes.
     *
     * @return list<string> The plaintext recovery codes, shown once.
     *
     * @throws RuntimeException When there is no enrolment to confirm or the code does not match.
     */
    public function confirmEnrolment(string $userId, string $code): array
    {
        $credential = $this->store->credential($userId);

        if ($credential === null) {
            throw new RuntimeException('There is no pending MFA enrolment.');
        }

        $secret = $this->box->decrypt($credential['envelope'], $this->associatedData($userId));

        // No replay floor during confirmation: the same code may legitimately have been used to test
        // the authenticator app a second before.
        $step = $this->totp->verify($secret, $code, null);

        if ($step === null) {
            throw new RuntimeException('The code does not match the enrolment secret.');
        }

        // The floor moves here as well, so the confirmation code cannot be replayed at login.
        if (!$this->store->advanceStep($userId, $step)) {
            throw new RuntimeException('The enrolment was confirmed by another request.');
        }

        $codes = [];

        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = bin2hex(random_bytes(8));
        }

        $this->store->replaceRecoveryCodes($userId, array_map($this->hash(...), $codes));

        return $codes;
    }

    public function verifyCode(string $userId, string $code): bool
    {
        $credential = $this->store->credential($userId);

        if ($credential === null || $credential['confirmedAt'] === null) {
            return false;
        }

        try {
            $secret = $this->box->decrypt($credential['envelope'], $this->associatedData($userId));
        } catch (RuntimeException) {
            return false;
        }

        $step = $this->totp->verify($secret, $code, $credential['lastStep']);

        if ($step === null) {
            return false;
        }

        // Atomic: two requests with the same valid code race here, and only one advances the floor.
        return $this->store->advanceStep($userId, $step);
    }

    public function verifyRecoveryCode(string $userId, string $code): bool
    {
        $normalised = strtolower(trim($code));

        if (preg_match('/^[0-9a-f]{16}$/', $normalised) !== 1) {
            return false;
        }

        return $this->store->consumeRecoveryCode($userId, $this->hash($normalised));
    }

    public function isEnrolled(string $userId): bool
    {
        $credential = $this->store->credential($userId);

        return $credential !== null && $credential['confirmedAt'] !== null;
    }

    public function unusedRecoveryCodeCount(string $userId): int
    {
        return count($this->store->unusedRecoveryCodes($userId));
    }

    private function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    private function associatedData(string $userId): string
    {
        // Binding to the user means an envelope copied into another account's row cannot be decrypted.
        return 'mfa:' . $userId;
    }
}
