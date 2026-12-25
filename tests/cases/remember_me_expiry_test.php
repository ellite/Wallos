<?php
require_once WALLOS_ROOT . '/includes/remember_me.php';
require_once WALLOS_ROOT . '/includes/local_password.php';

function wallos_test_remember_me_setup($db, $ageDays)
{
    wallos_test_create_user($db, 1, 'rememberme');
    if (!$db->querySingle('SELECT COUNT(*) FROM admin')) {
        $db->exec('INSERT INTO admin (login_disabled) VALUES (0)');
    }
    $db->exec('DELETE FROM login_tokens');
    $stmt = $db->prepare("INSERT INTO login_tokens (user_id, token, timestamp) VALUES (1, 'tok', datetime('now', :age))");
    $stmt->bindValue(':age', '-' . $ageDays . ' days', SQLITE3_TEXT);
    $stmt->execute();
    $_COOKIE['wallos_login'] = 'rememberme|tok|1';
}

wallos_test('an expired remember-me token is refused and deleted server-side', function () {
    $db = wallos_test_open_database();
    wallos_test_remember_me_setup($db, 400);
    assert_same(false, restoreSessionFromRememberMeCookie($db), 'a token older than 30 days cannot restore a session');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM login_tokens'), 'the expired token is deleted');
    unset($_COOKIE['wallos_login']);
    $db->close();
});

wallos_test('remember-me expiry source keeps the 30 day limit and the sensitive endpoints require the password', function () {
    assert_same(30 * 24 * 60 * 60, WALLOS_REMEMBER_ME_LIFETIME, 'lifetime is 30 days');
    foreach (['endpoints/user/save_user.php', 'endpoints/user/regenerateapikey.php',
        'endpoints/user/enable_totp.php', 'endpoints/user/disable_totp.php'] as $path) {
        assert_contains('wallos_require_current_password(', file_get_contents(WALLOS_ROOT . '/' . $path), $path . ' requires current_password');
    }
    foreach (['endpoints/user/enable_totp.php', 'endpoints/user/disable_totp.php'] as $path) {
        assert_contains('wallos_revoke_other_login_tokens(', file_get_contents(WALLOS_ROOT . '/' . $path), $path . ' revokes other remember-me logins');
    }
    assert_contains('wallos_bridge_require_password(', file_get_contents(WALLOS_ROOT . '/api/users/regenerate_api_key.php'), 'API key regeneration requires the password');
});

wallos_test('wallos_revoke_other_login_tokens keeps only the current token', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'rememberme');
    $db->exec("INSERT INTO login_tokens (user_id, token) VALUES (1, 'mine'), (1, 'other')");
    $_SESSION['token'] = 'mine';
    wallos_revoke_other_login_tokens($db, 1);
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM login_tokens'), 'only one token remains');
    assert_same('mine', $db->querySingle('SELECT token FROM login_tokens'), 'the current browser stays signed in');
    $db->close();
});
