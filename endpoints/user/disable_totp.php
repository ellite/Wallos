<?php

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/inputvalidation.php';
require_once '../../includes/validate_endpoint.php';

/**
 * Switch two-factor authentication off, or change nothing at all.
 *
 * The two writes have to agree. An account left with totp_enabled set and no
 * enrolment row cannot be logged into by any credential: login.php sends it to
 * totp.php, which then has no secret and no backup codes to check against. Both
 * call sites below reported success unconditionally, so a user in that state
 * had just been told 2FA was switched off.
 *
 * SQLite3 has no beginTransaction(), so the transaction is run as statements.
 *
 * @param  SQLite3 $db
 * @param  int     $userId
 * @return bool false when nothing was changed
 */
function wallos_disable_totp($db, $userId)
{
    if ($db->exec('BEGIN') === false) {
        return false;
    }

    $statement = $db->prepare('UPDATE user SET totp_enabled = 0 WHERE id = :id');
    $ok = $statement !== false;
    if ($ok) {
        $statement->bindValue(':id', $userId, SQLITE3_INTEGER);
        $ok = $statement->execute() !== false;
    }

    if ($ok) {
        $statement = $db->prepare('DELETE FROM totp WHERE user_id = :id');
        $ok = $statement !== false;
        if ($ok) {
            $statement->bindValue(':id', $userId, SQLITE3_INTEGER);
            $ok = $statement->execute() !== false;
        }
    }

    if (!$ok || $db->exec('COMMIT') === false) {
        $db->exec('ROLLBACK');

        return false;
    }

    return true;
}

if (!function_exists('trigger_deprecation')) {
    function trigger_deprecation($package, $version, $message, ...$args)
    {
        if (PHP_VERSION_ID >= 80000) {
            trigger_error(sprintf($message, ...$args), E_USER_DEPRECATED);
        }
    }
}

$statement = $db->prepare('SELECT totp_enabled FROM user WHERE id = :id');
$statement->bindValue(':id', $userId, SQLITE3_INTEGER);
$result = $statement->execute();
$row = $result->fetchArray(SQLITE3_ASSOC);

if ($row['totp_enabled'] == 0) {
    die(json_encode([
        "success" => false,
        "message" => "2FA is not enabled for this user",
        "reload" => true
    ]));
}

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

if (isset($data['totpCode']) && $data['totpCode'] != "") {
    require_once __DIR__ . '/../../includes/local_password.php';
    wallos_require_current_password($db, $userId, (string) ($data['current_password'] ?? ''), $i18n);

    require_once __DIR__ . '/../../libs/OTPHP/FactoryInterface.php';
    require_once __DIR__ . '/../../libs/OTPHP/Factory.php';
    require_once __DIR__ . '/../../libs/OTPHP/ParameterTrait.php';
    require_once __DIR__ . '/../../libs/OTPHP/OTPInterface.php';
    require_once __DIR__ . '/../../libs/OTPHP/OTP.php';
    require_once __DIR__ . '/../../libs/OTPHP/TOTPInterface.php';
    require_once __DIR__ . '/../../libs/OTPHP/TOTP.php';
    require_once __DIR__ . '/../../libs/Psr/Clock/ClockInterface.php';
    require_once __DIR__ . '/../../libs/OTPHP/InternalClock.php';
    require_once __DIR__ . '/../../libs/constant_time_encoding/Binary.php';
    require_once __DIR__ . '/../../libs/constant_time_encoding/EncoderInterface.php';
    require_once __DIR__ . '/../../libs/constant_time_encoding/Base32.php';

    $totp_code = $data['totpCode'];

    $statement = $db->prepare('SELECT totp_secret FROM totp WHERE user_id = :id');
    $statement->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $statement->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);
    $secret = $row['totp_secret'];

    $statement = $db->prepare('SELECT backup_codes FROM totp WHERE user_id = :id');
    $statement->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $statement->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);
    $backupCodes = $row['backup_codes'];

    $clock = new OTPHP\InternalClock();
    $totp = OTPHP\TOTP::createFromSecret($secret, $clock);
    $totp->setPeriod(30);

    if ($totp->verify($totp_code, null, 15)) {
        if (!wallos_disable_totp($db, $userId)) {
            die(json_encode([
                "success" => false,
                "message" => translate('error', $i18n)
            ]));
        }
        wallos_revoke_other_login_tokens($db, $userId);

        die(json_encode([
            "success" => true,
            "message" => translate('success', $i18n),
            "reload" => true
        ]));
    } else {
        // Compare the TOTP code agains the backup codes
        // Normalize TOTP input
        $totp_code = strtolower(trim((string) $totp_code));

        // Decode and normalize backup codes
        $backupCodes = json_decode($backupCodes, true);
        $normalizedBackupCodes = array_map(function ($code) {
            return strtolower(trim((string) $code));
        }, $backupCodes);

        // Search for the normalized code
        if (($key = array_search($totp_code, $normalizedBackupCodes)) !== false) {
            // Match found, disable TOTP
            if (!wallos_disable_totp($db, $userId)) {
                die(json_encode([
                    "success" => false,
                    "message" => translate('error', $i18n)
                ]));
            }
            wallos_revoke_other_login_tokens($db, $userId);

            die(json_encode([
                "success" => true,
                "message" => translate('success', $i18n),
                "reload" => true
            ]));
        } else {
            die(json_encode([
                "success" => false,
                "message" => translate('totp_code_incorrect', $i18n),
                "reload" => false
            ]));
        }

    }

} else {
    die(json_encode([
        "success" => false,
        "message" => translate('fields_missing', $i18n),
        "reload" => false
    ]));
}