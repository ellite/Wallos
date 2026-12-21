<?php

/*
  Checks the second factor of a sign-in: the current code, or one of the backup
  codes. Shared by the web page and the API, so that both count failed attempts,
  lock out and refuse a reused code in the same way.
*/

require_once __DIR__ . '/../libs/OTPHP/FactoryInterface.php';
require_once __DIR__ . '/../libs/OTPHP/Factory.php';
require_once __DIR__ . '/../libs/OTPHP/ParameterTrait.php';
require_once __DIR__ . '/../libs/OTPHP/OTPInterface.php';
require_once __DIR__ . '/../libs/OTPHP/OTP.php';
require_once __DIR__ . '/../libs/OTPHP/TOTPInterface.php';
require_once __DIR__ . '/../libs/OTPHP/TOTP.php';
require_once __DIR__ . '/../libs/Psr/Clock/ClockInterface.php';
require_once __DIR__ . '/../libs/OTPHP/InternalClock.php';
require_once __DIR__ . '/../libs/constant_time_encoding/Binary.php';
require_once __DIR__ . '/../libs/constant_time_encoding/EncoderInterface.php';
require_once __DIR__ . '/../libs/constant_time_encoding/Base32.php';

const WALLOS_TOTP_MAX_ATTEMPTS = 5;
const WALLOS_TOTP_LOCKOUT_SECONDS = 30;

/** @return array{valid: bool, locked: bool} */
function wallos_totp_check($db, $userId, $code)
{
    $code = (string) $code;

    $statement = $db->prepare('SELECT totp_secret, backup_codes, failed_attempts, lockout_until, last_totp_used FROM totp WHERE user_id = :id');
    $statement->bindValue(':id', $userId, SQLITE3_INTEGER);
    $row = $statement->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row) {
        return ['valid' => false, 'locked' => false];
    }

    // Brute-force protection: after too many consecutive failed verifications,
    // lock the account for a short period. State is persisted per account (not
    // per session) so it cannot be reset by re-doing the password step.
    if ((int) ($row['lockout_until'] ?? 0) > time()) {
        // Locked out: the submitted code is not even evaluated.
        return ['valid' => false, 'locked' => true];
    }

    $backupCodes = json_decode($row['backup_codes'], true) ?: [];
    $failedAttempts = (int) ($row['failed_attempts'] ?? 0);

    // Interpret last_totp_used as a TOTP time-step counter (used to reject reuse
    // of an already-consumed code). Legacy installs stored a raw unix timestamp
    // here, which is far larger than any current step, so normalise those by
    // dividing by the period.
    $period = 30;
    $leeway = 15;
    $now = time();
    $lastUsedStep = (int) ($row['last_totp_used'] ?? 0);
    if ($lastUsedStep > intdiv($now, $period)) {
        $lastUsedStep = intdiv($lastUsedStep, $period);
    }

    $totp = OTPHP\TOTP::createFromSecret($row['totp_secret'], new OTPHP\InternalClock());
    $totp->setPeriod($period);

    // Verify the code ourselves so we know which time-step matched. The
    // library's verify() only returns a boolean, but we need the step to
    // reject reuse of an already-consumed code (replay). This mirrors the
    // library's leeway logic: check the previous, current and next step.
    $matchedStep = null;
    foreach ([$now - $leeway, $now, $now + $leeway] as $candidate) {
        if ($candidate >= 0 && hash_equals($totp->at($candidate), $code)) {
            $matchedStep = intdiv($candidate, $period);
            break;
        }
    }

    // A code whose time-step has already been used is a replay.
    $valid = $matchedStep !== null && $matchedStep > $lastUsedStep;

    if ($valid) {
        // Record the matched time-step so the same code cannot be reused.
        $statement = $db->prepare('UPDATE totp SET last_totp_used = :last_totp_used WHERE user_id = :id');
        $statement->bindValue(':last_totp_used', $matchedStep, SQLITE3_INTEGER);
        $statement->bindValue(':id', $userId, SQLITE3_INTEGER);

        // The login still proceeds if this cannot be stored — the code was
        // genuine — but the replay window is then unguarded, so say so.
        if ($statement->execute() === false) {
            error_log('Wallos: could not record the used TOTP step for user '
                . (int) $userId . '; this code stays replayable until it expires');
        }
    } elseif (in_array($code, $backupCodes, true)) {
        $backupCodes = array_values(array_diff($backupCodes, [$code]));

        $statement = $db->prepare('UPDATE totp SET backup_codes = :backup_codes WHERE user_id = :id');
        $statement->bindValue(':backup_codes', json_encode($backupCodes), SQLITE3_TEXT);
        $statement->bindValue(':id', $userId, SQLITE3_INTEGER);

        // A backup code is single-use, so it counts only once it has
        // actually been struck off. Honouring one whose removal failed
        // would leave it usable indefinitely.
        $valid = $statement->execute() !== false;
    }

    // Update the brute-force counters. Tripping the lockout resets the count, so
    // a fresh window begins once it expires.
    $failedAttempts = $valid ? 0 : $failedAttempts + 1;
    $locked = $failedAttempts >= WALLOS_TOTP_MAX_ATTEMPTS;
    $statement = $db->prepare('UPDATE totp SET failed_attempts = :attempts, lockout_until = :lockout WHERE user_id = :id');
    $statement->bindValue(':attempts', $locked ? 0 : $failedAttempts, SQLITE3_INTEGER);
    $statement->bindValue(':lockout', $locked ? time() + WALLOS_TOTP_LOCKOUT_SECONDS : 0, SQLITE3_INTEGER);
    $statement->bindValue(':id', $userId, SQLITE3_INTEGER);
    $statement->execute();

    return ['valid' => $valid, 'locked' => $locked];
}
