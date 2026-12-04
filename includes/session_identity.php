<?php

/**
 * A logged-in PHP session only stores the account's id and username. Neither
 * is revoked when the account is deleted (self-delete or by an admin: PHP's
 * file sessions cannot be looked up by user), and SQLite used to hand a
 * deleted id straight to the next account created. A stale session would
 * then act as that new account.
 *
 * So the session's identity is re-checked against the user table on every
 * request: the id AND the username must still belong to the same row.
 */
function wallos_session_identity_is_current($db)
{
    $id = $_SESSION['userId'] ?? null;
    $username = $_SESSION['username'] ?? null;

    if (!is_numeric($id) || !is_string($username) || $username === '') {
        return false;
    }

    $stmt = $db->prepare('SELECT 1 FROM user WHERE id = :id AND username = :username');
    if ($stmt === false) {
        return false;
    }
    $stmt->bindValue(':id', (int) $id, SQLITE3_INTEGER);
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $result = $stmt->execute();

    return $result !== false && $result->fetchArray(SQLITE3_NUM) !== false;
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
