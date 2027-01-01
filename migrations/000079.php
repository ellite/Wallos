<?php

// Registration and the administrator's "add user" escaped names and email
// addresses twice ("josé" was stored as "jos&eacute;"). Store them escaped
// once, as validate() stores everything else.

$decodeTwice = function ($stored) {
    $stored = (string) $stored;
    $typed = htmlspecialchars_decode(html_entity_decode($stored, ENT_QUOTES | ENT_HTML401, 'UTF-8'), ENT_QUOTES);
    // Only a value that is exactly what the old code made is rewritten.
    return htmlentities(htmlspecialchars($typed)) === $stored ? htmlspecialchars($typed) : $stored;
};

$users = [];
$result = $db->query('SELECT id, username, firstname, lastname, email FROM user');
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $users[] = $row;
}

foreach ($users as $user) {
    foreach (['username', 'firstname', 'lastname', 'email'] as $column) {
        $old = (string) $user[$column];
        $new = $decodeTwice($old);
        if ($new === $old) {
            continue;
        }

        // Never make two accounts share a name or an address.
        if ($column === 'username' || $column === 'email') {
            $taken = $db->prepare("SELECT COUNT(*) FROM user WHERE $column = :value AND id != :id");
            $taken->bindValue(':value', $new, SQLITE3_TEXT);
            $taken->bindValue(':id', $user['id'], SQLITE3_INTEGER);
            if ($taken->execute()->fetchArray(SQLITE3_NUM)[0] > 0) {
                continue;
            }
        }

        $update = $db->prepare("UPDATE user SET $column = :new WHERE id = :id");
        $update->bindValue(':new', $new, SQLITE3_TEXT);
        $update->bindValue(':id', $user['id'], SQLITE3_INTEGER);
        $update->execute();

        // The first household member was named after the account.
        if ($column === 'username') {
            $member = $db->prepare('UPDATE household SET name = :new WHERE user_id = :id AND name = :old');
            $member->bindValue(':new', $new, SQLITE3_TEXT);
            $member->bindValue(':old', $old, SQLITE3_TEXT);
            $member->bindValue(':id', $user['id'], SQLITE3_INTEGER);
            $member->execute();
        }
    }
}

?>
