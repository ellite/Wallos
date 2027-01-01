<?php

require_once __DIR__ . '/login_token_hash.php';

function wallos_profile_password_error($user, $currentPassword)
{
    if ($user && isset($user['local_password_set']) && (int) $user['local_password_set'] === 0) {
        return 'oidc_password_managed';
    }
    // NULL is an older OIDC account whose password history is unknown.
    // It must still prove knowledge of the current password.
    if (!$user || $currentPassword === '' || !password_verify($currentPassword, $user['password'])) {
        return 'current_password_incorrect';
    }
    return null;
}

/**
 * Ends a web request with a JSON refusal unless $currentPassword is the
 * account's current password. Failures count towards the login throttle.
 * Used for actions a stolen session or remember-me cookie must not be enough for.
 */
function wallos_require_current_password($db, $userId, $currentPassword, $i18n)
{
    require_once __DIR__ . '/login_throttle.php';

    $username = (string) ($_SESSION['username'] ?? '');
    $ip = wallos_login_client_ip();
    if (wallos_login_is_throttled($db, $username, $ip)) {
        die(json_encode(["success" => false, "message" => translate('too_many_login_attempts', $i18n)]));
    }

    $stmt = $db->prepare('SELECT password, local_password_set FROM user WHERE id = :id');
    $stmt->bindValue(':id', (int) $userId, SQLITE3_INTEGER);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    $error = wallos_profile_password_error($user, is_string($currentPassword) ? $currentPassword : '');
    if ($error !== null) {
        if ($error === 'current_password_incorrect') {
            wallos_login_record_failure($db, $username, $ip);
        }
        die(json_encode(["success" => false, "message" => translate($error, $i18n)]));
    }
    wallos_login_clear_failures($db, $username, $ip);
}

/** Ends every remember-me login except the one this browser is using. */
function wallos_revoke_other_login_tokens($db, $userId)
{
    $stmt = $db->prepare('DELETE FROM login_tokens WHERE user_id = :userId AND token != :token');
    $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':token', wallos_hash_login_token($_SESSION['token'] ?? ''), SQLITE3_TEXT);
    $stmt->execute();
}
