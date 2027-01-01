<?php
require_once __DIR__ . '/api_bridge_test.php';

/** Signs in through the API as bob, with an empty throttle unless told otherwise. */
function wallos_login_call(array $body, $fresh = true)
{
    if ($fresh) {
        wallos_http_app()['db']->exec('DELETE FROM login_attempts');
    }

    return wallos_http_call('api/users/login.php', ['json' => $body + ['username' => 'bob', 'password' => 'secret-bob']]);
}

wallos_test('API login: gives the key for the right password and nothing else', function () {
    $db = wallos_http_app()['db'];

    [$response, $headers] = wallos_login_call([]);
    assert_same('key-bob', $response['api_key'] ?? null, 'the key of the account');
    assert_same(0, preg_match('/^Set-Cookie:/mi', $headers), 'no session cookie');

    [$response] = wallos_login_call(['password' => 'wrong']);
    assert_same('invalid_login', $response['code'] ?? null, 'wrong password');
    assert_same(false, isset($response['api_key']), 'no key with a wrong password');
    [$response] = wallos_login_call(['username' => 'nobody']);
    assert_same('invalid_login', $response['code'] ?? null, 'unknown user reads the same');
    [$response] = wallos_http_call('api/users/login.php?username=bob&password=secret-bob');
    assert_same(false, $response['success'] ?? null, 'GET refused');

    $db->exec('DELETE FROM login_attempts');
    for ($i = 0; $i < 5; $i++) {
        wallos_login_call(['password' => 'wrong'], false);
    }
    [$response] = wallos_login_call([], false);
    assert_same('too_many_attempts', $response['code'] ?? null, 'throttled, even with the right password');

    $db->exec("INSERT INTO email_verification (user_id, email, token, email_sent) VALUES (2, 'bob@example.com', 'x', 1)");
    [$response] = wallos_login_call([]);
    assert_same('email_not_verified', $response['code'] ?? null, 'unverified email');
    $db->exec('DELETE FROM email_verification');
    $db->exec('DELETE FROM login_attempts');
});

wallos_test('login: failed attempts count per account, however the name is typed', function () {
    $db = wallos_http_app()['db'];
    // Every real account has a settings row; the login page reads the theme from it.
    $db->exec('INSERT INTO settings (user_id) SELECT 2 WHERE NOT EXISTS (SELECT 1 FROM settings WHERE user_id = 2)');
    copy(WALLOS_ROOT . '/login.php', wallos_http_app()['root'] . '/login.php');
    $page = function ($username, $password) {
        [, , $status] = wallos_http_call('login.php', ['form' => http_build_query(['username' => $username, 'password' => $password])]);
        return $status;
    };

    wallos_login_call(['password' => 'wrong']);
    foreach ([' bob', 'bob ', 'b\\ob'] as $name) {
        wallos_login_call(['username' => $name, 'password' => 'wrong'], false);
    }
    assert_same(200, $page("bob\t", 'wrong'), 'refused on the login page, the fifth failure');
    foreach (['bob', 'bob ', 'b\\ob'] as $name) {
        [$response] = wallos_login_call(['username' => $name], false);
        assert_same('too_many_attempts', $response['code'] ?? null, "[$name] throttled in the API");
        assert_same(200, $page($name, 'secret-bob'), "[$name] throttled on the login page");
    }

    $db->exec('DELETE FROM login_attempts');
    assert_same(302, $page('bob ', 'secret-bob'), 'signs in when not throttled');

    // An account from before names were escaped once
    $db->exec("UPDATE user SET username = 'jos&eacute;' WHERE id = 2");
    foreach (['josé', 'jos&eacute;', 'josé', 'jos&eacute;'] as $name) {
        wallos_login_call(['username' => $name, 'password' => 'wrong'], false);
    }
    [$response] = wallos_login_call(['username' => 'josé'], false);
    assert_same('key-bob', $response['api_key'] ?? null, 'four failures are not too many');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM login_attempts'), 'and signing in clears them for every spelling');
    foreach (['josé', 'jos&eacute;', 'josé', 'jos&eacute;', 'josé'] as $name) {
        wallos_login_call(['username' => $name, 'password' => 'wrong'], false);
    }
    foreach (['josé', 'jos&eacute;'] as $name) {
        [$response] = wallos_login_call(['username' => $name], false);
        assert_same('too_many_attempts', $response['code'] ?? null, "[$name] throttled");
    }

    $db->exec("UPDATE user SET username = 'bob' WHERE id = 2");
    $db->exec('DELETE FROM login_attempts');
});

wallos_test('API login: asks for the second factor, and takes each code once', function () {
    require_once WALLOS_ROOT . '/includes/totp_verify.php';
    $db = wallos_http_app()['db'];
    $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
    $db->exec("INSERT INTO totp (user_id, totp_secret, backup_codes, last_totp_used) VALUES (2, '$secret', '[\"backup-one\",\"backup-two\"]', 0)");
    $db->exec('UPDATE user SET totp_enabled = 1 WHERE id = 2');

    [$response] = wallos_login_call([]);
    assert_same('totp_required', $response['code'] ?? null, 'code asked for');
    assert_same(false, isset($response['api_key']), 'no key without it');
    [$response] = wallos_login_call(['password' => 'wrong', 'totp_code' => 'backup-one']);
    assert_same('invalid_login', $response['code'] ?? null, 'the password is checked first');
    [$response] = wallos_login_call(['totp_code' => '000000x']);
    assert_same('invalid_totp', $response['code'] ?? null, 'wrong code');

    $code = OTPHP\TOTP::createFromSecret($secret, new OTPHP\InternalClock())->now();
    [$response] = wallos_login_call(['totp_code' => $code]);
    assert_same('key-bob', $response['api_key'] ?? null, 'current code');
    [$response] = wallos_login_call(['totp_code' => $code]);
    assert_same('invalid_totp', $response['code'] ?? null, 'same code refused');

    [$response] = wallos_login_call(['totp_code' => 'backup-one']);
    assert_same('key-bob', $response['api_key'] ?? null, 'backup code');
    [$response] = wallos_login_call(['totp_code' => 'backup-one']);
    assert_same('invalid_totp', $response['code'] ?? null, 'backup code is used up');
    assert_same('["backup-two"]', $db->querySingle('SELECT backup_codes FROM totp WHERE user_id = 2'), 'struck off');

    for ($i = 0; $i < 5; $i++) {
        wallos_login_call(['totp_code' => 'nope']);
    }
    [$response] = wallos_login_call(['totp_code' => 'backup-two']);
    assert_same('invalid_totp', $response['code'] ?? null, 'locked out');

    $db->exec('UPDATE user SET totp_enabled = 0 WHERE id = 2');
    $db->exec('DELETE FROM totp WHERE user_id = 2');
    $db->exec('DELETE FROM login_attempts');
});

wallos_test('API login: refused where only single sign-on is allowed', function () {
    $db = wallos_http_app()['db'];
    $db->exec('DELETE FROM oauth_settings');
    $db->exec("INSERT INTO oauth_settings (id, name, client_id, client_secret, authorization_url, token_url, user_info_url, redirect_url, logout_url, user_identifier_field, scopes, auth_style, auto_create_user, password_login_disabled)
        VALUES (1, 'SSO', 'id', 'secret', 'https://sso.example/auth', 'https://sso.example/token', 'https://sso.example/user', 'https://wallos.example', '', 'sub', 'openid', 'auto', 0, 1)");
    $db->exec('UPDATE admin SET oidc_oauth_enabled = 1');

    [$response] = wallos_login_call([]);
    $db->exec('UPDATE admin SET oidc_oauth_enabled = 0');
    $db->exec('DELETE FROM oauth_settings');

    assert_same('password_login_disabled', $response['code'] ?? null, 'no password sign-in');
    assert_same(false, isset($response['api_key']), 'no key');
});

wallos_test('login throttle: signing in to a case variant leaves the other account its failures', function () {
    require_once WALLOS_ROOT . '/includes/login_throttle.php';
    $db = wallos_test_open_database();
    for ($i = 0; $i < 4; $i++) {
        wallos_login_record_failure($db, 'alice', '192.0.2.1');
    }
    wallos_login_clear_failures($db, 'Alice', '192.0.2.1');
    assert_same(4, $db->querySingle('SELECT COUNT(*) FROM login_attempts'), 'nothing of alice is cleared');
    wallos_login_record_failure($db, 'alice', '192.0.2.1');
    assert_same(true, wallos_login_is_throttled($db, 'alice', '192.0.2.1'), 'the fifth failure locks alice');
    assert_same(false, wallos_login_is_throttled($db, 'Alice', '192.0.2.1'), 'and not the other account');
    $db->close();
});
