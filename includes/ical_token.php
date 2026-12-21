<?php

/** The account's calendar-only token, made on first use. */
function wallos_ical_token($db, $userId)
{
    $stmt = $db->prepare('SELECT ical_token FROM user WHERE id = :userId');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $token = (string) ($stmt->execute()->fetchArray(SQLITE3_ASSOC)['ical_token'] ?? '');
    if ($token !== '') {
        return $token;
    }

    $token = bin2hex(random_bytes(32));
    $stmt = $db->prepare('UPDATE user SET ical_token = :token WHERE id = :userId');
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return $token;
}
