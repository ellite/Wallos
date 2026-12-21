<?php

/*
  Signing the mobile app in through the browser, so that whatever the web accepts
  (single sign-on included) works for the app too.

  The app opens app_login.php with the SHA-256 of a secret it keeps. Once the
  person has signed in and agreed, the browser is sent back to the app with a
  one-time code, which api/users/app_token.php trades for the API key only
  together with that secret (RFC 7636, PKCE). Another app that catches the
  redirect gets a code it cannot use.
*/

// Fixed, never taken from the request: the code must not be sendable elsewhere.
const WALLOS_APP_SIGN_IN_URL = 'wallos://auth';
const WALLOS_APP_SIGN_IN_SECONDS = 600;
const WALLOS_APP_CODE_SECONDS = 120;

function wallos_base64url($bytes)
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Remembers, in the web session, that the app is waiting for this sign-in. */
function wallos_app_sign_in_start($challenge, $state, $sso)
{
    if (!is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge)
        || !is_string($state) || !preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $state)) {
        return false;
    }
    $_SESSION['app_sign_in'] = [
        'challenge' => $challenge,
        'state' => $state,
        'sso' => (bool) $sso,
        'expires' => time() + WALLOS_APP_SIGN_IN_SECONDS,
    ];

    return true;
}

/** The waiting sign-in, or null. */
function wallos_app_sign_in_pending()
{
    $pending = $_SESSION['app_sign_in'] ?? null;
    if ($pending && $pending['expires'] < time()) {
        unset($_SESSION['app_sign_in']);
        return null;
    }

    return $pending;
}

/** A new one-time code for the account, stored only as a hash. */
function wallos_app_sign_in_issue($db, $userId, $challenge)
{
    $db->exec('DELETE FROM app_sign_in_codes WHERE expires_at < ' . time());

    $code = bin2hex(random_bytes(32));
    $stmt = $db->prepare('INSERT INTO app_sign_in_codes (code_hash, user_id, challenge, expires_at) VALUES (:hash, :userId, :challenge, :expires)');
    $stmt->bindValue(':hash', hash('sha256', $code), SQLITE3_TEXT);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':challenge', $challenge, SQLITE3_TEXT);
    $stmt->bindValue(':expires', time() + WALLOS_APP_CODE_SECONDS, SQLITE3_INTEGER);

    return $stmt->execute() === false ? null : $code;
}

/** The account a code stands for, or null. Any attempt uses the code up. */
function wallos_app_sign_in_redeem($db, $code, $verifier)
{
    $hash = hash('sha256', $code);
    $stmt = $db->prepare('SELECT user_id, challenge, expires_at FROM app_sign_in_codes WHERE code_hash = :hash');
    $stmt->bindValue(':hash', $hash, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row) {
        return null;
    }

    $stmt = $db->prepare('DELETE FROM app_sign_in_codes WHERE code_hash = :hash');
    $stmt->bindValue(':hash', $hash, SQLITE3_TEXT);
    $stmt->execute();
    // Of two requests with one code, only the one that removed it goes on.
    if ($db->changes() !== 1) {
        return null;
    }

    if ($row['expires_at'] < time() || !hash_equals($row['challenge'], wallos_base64url(hash('sha256', $verifier, true)))) {
        return null;
    }

    return (int) $row['user_id'];
}
