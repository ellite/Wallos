<?php

require_once __DIR__ . '/inputvalidation.php';

/**
 * The account a typed username belongs to, or false.
 *
 * Usernames are stored HTML-escaped by validate(), so the typed name is escaped
 * the same way before it is compared. Registration used to escape them twice
 * ("josé" became "jos&eacute;"), and the oldest accounts are stored as typed;
 * both spellings are still found. As in validate(), spaces around the name and
 * backslashes do not count, so several typed names can mean one account: the
 * login throttle has to be given the stored name.
 */
function wallos_find_user_by_username($db, $username)
{
    $username = (string) $username;
    $escaped = validate($username);

    $stmt = $db->prepare('SELECT * FROM user WHERE username IN (:typed, :escaped, :escapedTwice)
                          ORDER BY username = :typed DESC, username = :escaped DESC LIMIT 1');
    $stmt->bindValue(':typed', $username, SQLITE3_TEXT);
    $stmt->bindValue(':escaped', $escaped, SQLITE3_TEXT);
    $stmt->bindValue(':escapedTwice', htmlentities($escaped), SQLITE3_TEXT);

    return $stmt->execute()->fetchArray(SQLITE3_ASSOC);
}
