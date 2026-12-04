<?php

/**
 * A logged-in PHP session only stores the account's id and username. Neither
 * is revoked when the account is deleted (self-delete or by an admin: PHP's
 * file sessions cannot be looked up by user), and SQLite used to hand a
 * deleted id straight to the next account created. A stale session would
 * then act as that new account.
 *
 * So the session's identity is re-checked against the user table on every
 * request: the id AND the username must still belong to the same row, and the
 * credential stamp taken at login must still match the account's password, so
 * changing or resetting the password ends every other signed-in session.
 */
function wallos_session_identity_is_current($db)
{
    $id = $_SESSION['userId'] ?? null;
    $username = $_SESSION['username'] ?? null;
    $stamp = $_SESSION['credential_stamp'] ?? null;

    if (!is_numeric($id) || !is_string($username) || $username === '' || !is_string($stamp) || $stamp === '') {
        return false;
    }

    $stmt = $db->prepare('SELECT password FROM user WHERE id = :id AND username = :username');
    if ($stmt === false) {
        return false;
    }
    $stmt->bindValue(':id', (int) $id, SQLITE3_INTEGER);
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $result = $stmt->execute();
    $row = $result !== false ? $result->fetchArray(SQLITE3_ASSOC) : false;

    return $row !== false && hash_equals(wallos_credential_stamp($row['password']), $stamp);
}

/**
 * A value that changes whenever the account's password hash changes. Kept in
 * the session, never sent to the browser.
 */
function wallos_credential_stamp($passwordHash)
{
    return hash('sha256', 'wallos-session|' . (string) $passwordHash);
}

/**
 * Records the signed-in account's current credential stamp in the session.
 * Called wherever a session is marked as logged in, and after this session's
 * own password change so it is not signed out by it.
 */
function wallos_session_bind_credentials($db)
{
    $stmt = $db->prepare('SELECT password FROM user WHERE id = :id');
    if ($stmt === false) {
        return;
    }
    $stmt->bindValue(':id', (int) ($_SESSION['userId'] ?? 0), SQLITE3_INTEGER);
    $result = $stmt->execute();
    $row = $result !== false ? $result->fetchArray(SQLITE3_ASSOC) : false;
    if ($row !== false) {
        $_SESSION['credential_stamp'] = wallos_credential_stamp($row['password']);
    }
}

/**
 * Drops everything the session holds and moves it to a fresh id, deleting
 * the old session file, so a copied cookie no longer resolves to anything.
 * The session stays active, so callers can still restore from a valid
 * remember-me cookie afterwards.
 */
function wallos_reset_session()
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}
