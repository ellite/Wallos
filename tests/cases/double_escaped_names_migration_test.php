<?php

wallos_test('migration 79 stores doubly escaped account names escaped once', function () {
    $db = new SQLite3(wallos_test_database());
    $db->busyTimeout(5000);

    $legacy = function ($typed) {
        return htmlentities(htmlspecialchars($typed));
    };
    $insert = function ($id, $username, $firstname, $email) use ($db) {
        wallos_test_create_user($db, $id, 'user' . $id);
        $stmt = $db->prepare('UPDATE user SET username = :u, firstname = :f, lastname = :f, email = :e WHERE id = :id');
        $stmt->bindValue(':u', $username, SQLITE3_TEXT);
        $stmt->bindValue(':f', $firstname, SQLITE3_TEXT);
        $stmt->bindValue(':e', $email, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->execute();
        $stmt = $db->prepare('INSERT INTO household (name, user_id) VALUES (:u, :id)');
        $stmt->bindValue(':u', $username, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->execute();
    };

    $insert(1, $legacy('josé'), $legacy("Zoë O'Hara"), $legacy("o'hara@example.test"));
    $insert(2, $legacy('R&D <b>'), $legacy('"Q"'), 'plain@example.test');
    // Already escaped once, or stored as typed: left alone.
    $insert(3, 'O&#039;Brien', 'R&amp;D', 'e&amp;e@example.test');
    $insert(4, 'Ünal', 'A&B', 'unal@example.test');
    // Rewriting would collide with an account that already has the name.
    $insert(5, 'maría', 'x', 'm1@example.test');
    $insert(6, $legacy('maría'), 'x', 'm2@example.test');

    require WALLOS_ROOT . '/migrations/000079.php';
    require WALLOS_ROOT . '/migrations/000079.php'; // running it again changes nothing

    $user = function ($id) use ($db) {
        return $db->querySingle("SELECT username, firstname, lastname, email FROM user WHERE id = $id", true);
    };
    $member = function ($id) use ($db) {
        return $db->querySingle("SELECT name FROM household WHERE user_id = $id ORDER BY id DESC");
    };

    assert_same(['username' => 'josé', 'firstname' => 'Zoë O&#039;Hara', 'lastname' => 'Zoë O&#039;Hara', 'email' => 'o&#039;hara@example.test'], $user(1), 'accents, apostrophe');
    assert_same('josé', $member(1), 'household member follows');
    assert_same('R&amp;D &lt;b&gt;', $user(2)['username'], 'markup stays escaped');
    assert_same('&quot;Q&quot;', $user(2)['firstname'], 'quotes stay escaped');
    assert_same(['username' => 'O&#039;Brien', 'firstname' => 'R&amp;D', 'lastname' => 'R&amp;D', 'email' => 'e&amp;e@example.test'], $user(3), 'escaped once is untouched');
    assert_same(['username' => 'Ünal', 'firstname' => 'A&B', 'lastname' => 'A&B', 'email' => 'unal@example.test'], $user(4), 'stored as typed is untouched');
    assert_same($legacy('maría'), $user(6)['username'], 'no duplicate account names');
    assert_same($legacy('maría'), $member(6), 'and its household member is untouched');
    $db->close();
});
