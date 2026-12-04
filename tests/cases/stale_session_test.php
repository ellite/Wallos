<?php
/*
  A deleted account's session must not act as whoever is created next.

  The session stored only an id and a username, endpoints trusted the id as-is,
  pages looked the account up by username alone, and SQLite gave a deleted
  highest id to the next account. A kept cookie from a deleted account could
  then rotate the new account's API key.
*/
require_once WALLOS_ROOT . '/includes/session_identity.php';

function stale_session_with($session, $body)
{
    $previous = $_SESSION ?? null;
    $_SESSION = $session;
    try {
        $body();
    } finally {
        $_SESSION = $previous;
    }
}

wallos_test('a session is current only while its id and username still name the same account', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 2, 'alice');

    $stamp = wallos_credential_stamp('x');
    stale_session_with(['loggedin' => true, 'userId' => 2, 'username' => 'alice', 'credential_stamp' => $stamp], function () use ($db) {
        assert_same(true, wallos_session_identity_is_current($db), 'a live account is accepted');
    });

    $db->exec('DELETE FROM user WHERE id = 2');
    stale_session_with(['loggedin' => true, 'userId' => 2, 'username' => 'alice', 'credential_stamp' => $stamp], function () use ($db) {
        assert_same(false, wallos_session_identity_is_current($db), 'a deleted account is refused');
    });

    // The id comes back for somebody else (what SQLite did before 000073).
    $db->exec("INSERT INTO user (id, username, email, password, main_currency) VALUES (2, 'victim', 'v@example.com', 'x', 1)");
    stale_session_with(['loggedin' => true, 'userId' => 2, 'username' => 'alice', 'credential_stamp' => $stamp], function () use ($db) {
        assert_same(false, wallos_session_identity_is_current($db), 'a reused id with another username is refused');
    });

    // The username comes back on a different id.
    $db->exec("INSERT INTO user (id, username, email, password, main_currency) VALUES (3, 'alice', 'a2@example.com', 'x', 1)");
    stale_session_with(['loggedin' => true, 'userId' => 2, 'username' => 'alice', 'credential_stamp' => $stamp], function () use ($db) {
        assert_same(false, wallos_session_identity_is_current($db), 'a reused username on another id is refused');
    });

    foreach ([[], ['userId' => 3], ['username' => 'alice'], ['userId' => 'x', 'username' => 'alice'], ['userId' => 3, 'username' => ''],
        ['userId' => 3, 'username' => 'alice'], ['userId' => 3, 'username' => 'alice', 'credential_stamp' => '']] as $session) {
        stale_session_with($session, function () use ($db, $session) {
            assert_same(false, wallos_session_identity_is_current($db), 'incomplete session ' . json_encode($session) . ' is refused');
        });
    }
    $db->close();
});

wallos_test('changing or resetting the password ends other sessions, and a re-bound session survives (GHSA-q3vp)', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 2, 'alice');
    $session = ['loggedin' => true, 'userId' => 2, 'username' => 'alice', 'credential_stamp' => ''];

    stale_session_with($session, function () use ($db) {
        wallos_session_bind_credentials($db);
        assert_same(wallos_credential_stamp('x'), $_SESSION['credential_stamp'], 'login binds the current credential stamp');
        assert_same(true, wallos_session_identity_is_current($db), 'a freshly bound session is current');
        $other = $_SESSION;

        $db->exec("UPDATE user SET password = 'new-hash' WHERE id = 2");
        assert_same(false, wallos_session_identity_is_current($db), 'another device is signed out by the password change');

        wallos_session_bind_credentials($db);
        assert_same(true, wallos_session_identity_is_current($db), 'the session that changed it is re-bound and stays in');

        $_SESSION = $other;
        assert_same(false, wallos_session_identity_is_current($db), 'the old stamp stays rejected');
    });
    $db->close();
});

wallos_test('every login site binds the credential stamp, and both password writes re-bind', function () {
    foreach (['login.php' => 2, 'totp.php' => 1, 'includes/remember_me.php' => 1, 'includes/oidc/oidc_login.php' => 1,
        'endpoints/user/save_user.php' => 1, 'passwordreset.php' => 1] as $path => $count) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_same($count, substr_count($source, 'wallos_session_bind_credentials($db)'), $path . ' binds the stamp');
    }
    foreach (['login.php', 'totp.php', 'includes/remember_me.php', 'includes/oidc/oidc_login.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_same(substr_count($source, "\$_SESSION['loggedin'] = true"), substr_count($source, 'wallos_session_bind_credentials($db)'),
            $path . ' binds the stamp wherever it logs a session in');
    }
});

wallos_test('user ids are never handed out twice after migration 000073', function () {
    $db = wallos_test_open_database();
    $sql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
    assert_contains('AUTOINCREMENT', $sql, 'the user table uses AUTOINCREMENT');

    wallos_test_create_user($db, 1, 'admin');
    wallos_test_create_user($db, 2, 'attacker');
    $db->exec('DELETE FROM user WHERE id = 2');
    $db->exec("INSERT INTO user (username, email, password, main_currency) VALUES ('victim', 'v@example.com', 'x', 1)");
    assert_same(3, $db->lastInsertRowID(), 'the deleted highest id is not reused');
    $db->close();
});

wallos_test('migration 000073 keeps every row, column and index of an existing user table', function () {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec('CREATE TABLE user (
        id INTEGER PRIMARY KEY,
        username TEXT NOT NULL,
        email TEXT NOT NULL,
        password TEXT NOT NULL,
        main_currency INTEGER NOT NULL,
        avatar TEXT, language TEXT DEFAULT "en", api_key TEXT, local_password_set INTEGER DEFAULT 1 CHECK (local_password_set IN (0, 1)),
        FOREIGN KEY(main_currency) REFERENCES currencies(id)
    )');
    $db->exec('CREATE INDEX user_username ON user (username)');
    $db->exec("INSERT INTO user (id, username, email, password, main_currency, api_key) VALUES (1, 'admin', 'a@x', 'h1', 1, 'k1'), (2, 'bob', 'b@x', 'h2', 1, 'k2'), (5, 'eve', 'e@x', 'h5', 1, NULL)");
    $before = [];
    $r = $db->query('SELECT * FROM user ORDER BY id');
    while ($row = $r->fetchArray(SQLITE3_ASSOC)) $before[] = $row;

    require WALLOS_ROOT . '/migrations/000073.php';

    $after = [];
    $r = $db->query('SELECT * FROM user ORDER BY id');
    while ($row = $r->fetchArray(SQLITE3_ASSOC)) $after[] = $row;
    assert_same($before, $after, 'rows, ids and columns are unchanged');
    assert_same(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_username'"), 'the index is recreated');
    assert_same(0, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'user_autoincrement'"), 'no leftover table');

    $db->exec('DELETE FROM user WHERE id = 5');
    $db->exec("INSERT INTO user (username, email, password, main_currency) VALUES ('new', 'n@x', 'h', 1)");
    assert_same(6, $db->lastInsertRowID(), 'an id deleted after the migration is not reused');

    // Running it again changes nothing.
    $sql = $db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'user'");
    require WALLOS_ROOT . '/migrations/000073.php';
    assert_same($sql, $db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'user'"), 'idempotent');
    $db->close();
});

wallos_test('pages and endpoints re-check the session identity, and self-delete ends the session', function () {
    $connect = file_get_contents(WALLOS_ROOT . '/includes/connect_endpoint.php');
    assert_contains('wallos_session_identity_is_current($db)', $connect, 'endpoints re-check the session');

    $check = file_get_contents(WALLOS_ROOT . '/includes/checksession.php');
    assert_contains('WHERE id = :id AND username = :username', $check, 'pages match on id and username');
    assert_not_contains('SELECT * FROM user WHERE username = :username"', $check, 'pages no longer match on username alone');

    $delete = file_get_contents(WALLOS_ROOT . '/endpoints/settings/deleteaccount.php');
    assert_contains('session_destroy()', $delete, 'self-delete destroys the session');
});
