<?php
require_once __DIR__ . '/api_bridge_test.php';

wallos_test('API register: follows the registration page, and the new account can sign in', function () {
    $db = wallos_http_app()['db'];
    $account = [
        'username' => 'carol', 'firstname' => 'Carol', 'lastname' => 'C', 'email' => 'carol@example.test',
        'password' => 'carol-password', 'confirm_password' => 'carol-password', 'main_currency' => 'USD', 'language' => 'en',
    ];
    $had = $db->querySingle('SELECT registrations_open FROM admin');
    $hadMax = $db->querySingle('SELECT max_users FROM admin');

    $db->exec('UPDATE admin SET registrations_open = 0');
    [$response] = wallos_http_call('api/users/register.php', ['json' => $account]);
    assert_same('registration_closed', $response['code'] ?? null, 'closed while registrations are off');

    $db->exec('UPDATE admin SET registrations_open = 1, max_users = 2');
    [$response] = wallos_http_call('api/users/register.php', ['json' => $account]);
    assert_same('registration_closed', $response['code'] ?? null, 'closed at the user limit');

    $db->exec('UPDATE admin SET max_users = 0');
    [$response] = wallos_http_call('api/users/login_options.php');
    assert_same(true, $response['registration'] ?? null, 'offered now');
    assert_same(false, $response['no_users'] ?? null, 'there are users');

    foreach ([
        'password_mismatch' => ['confirm_password' => 'other'],
        'username_exists' => ['username' => 'bob'],
        'invalid_email' => ['email' => 'not-an-email'],
        'invalid_currency' => ['main_currency' => 'XXX'],
        'missing_fields' => ['password' => ''],
    ] as $code => $change) {
        [$response] = wallos_http_call('api/users/register.php', ['json' => $change + $account]);
        assert_same($code, $response['code'] ?? null, "refused: $code");
    }
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM user'), 'nothing was made by the refusals');

    [$response] = wallos_http_call('api/users/register.php', ['json' => $account]);
    assert_same(true, $response['success'] ?? null, 'registered: ' . ($response['message'] ?? ''));
    assert_same(false, $response['require_validation'] ?? null, 'no email check asked for');
    $id = (int) $db->querySingle("SELECT id FROM user WHERE username = 'carol'");
    assert_true($id > 2, 'the account exists');
    assert_true(password_verify('carol-password', $db->querySingle("SELECT password FROM user WHERE id = $id")), 'with a hashed password');
    assert_same(34, (int) $db->querySingle("SELECT COUNT(*) FROM currencies WHERE user_id = $id"), 'currencies');
    assert_true((int) $db->querySingle("SELECT COUNT(*) FROM categories WHERE user_id = $id") > 0, 'categories');

    [$response] = wallos_http_call('api/users/register.php', ['json' => ['email' => 'other@example.test'] + $account]);
    assert_same('username_exists', $response['code'] ?? null, 'a second time');
    [$response] = wallos_http_call('api/users/register.php', ['json' => ['username' => 'carol2'] + $account]);
    assert_same('email_exists', $response['code'] ?? null, 'the same email');

    [$response] = wallos_http_call('api/users/login.php', ['json' => ['username' => 'carol', 'password' => 'carol-password']]);
    assert_same(64, strlen($response['api_key'] ?? ''), 'signs in');

    foreach (['user', 'household', 'categories', 'payment_methods', 'currencies', 'settings'] as $table) {
        $db->exec("DELETE FROM $table WHERE " . ($table === 'user' ? 'id' : 'user_id') . " = $id");
    }
    $db->exec("UPDATE admin SET registrations_open = $had, max_users = $hadMax");
});

/** Signs in on the login page with "remember me". Returns the session's Cookie header, or null when refused. */
function wallos_web_login($username, $password)
{
    $app = wallos_http_app();
    copy(WALLOS_ROOT . '/login.php', $app['root'] . '/login.php');
    [, $headers, $status] = wallos_http_call('login.php',
        ['form' => http_build_query(['username' => $username, 'password' => $password, 'remember' => 1])]);
    preg_match_all('/^Set-Cookie: ([^;\r\n]+)/mi', $headers, $cookies);

    return $status === 302 ? 'Cookie: ' . implode('; ', $cookies[1]) : null;
}

wallos_test('names with accents and special characters can sign in after registering', function () {
    $db = wallos_http_app()['db'];
    $had = $db->querySingle('SELECT registrations_open FROM admin');
    $hadMax = $db->querySingle('SELECT max_users FROM admin');
    $db->exec('UPDATE admin SET registrations_open = 1, max_users = 0');
    $password = 'some-password';
    $account = ['password' => $password, 'confirm_password' => $password, 'main_currency' => 'USD'];

    $stored = ['josé' => 'josé', "O'Brien" => 'O&#039;Brien'];
    foreach (array_keys($stored) as $i => $name) {
        // One registers, the administrator adds the other.
        $body = ['username' => $name, 'email' => "accent$i@example.test"] + $account;
        [$response] = $i % 2 === 0
            ? wallos_http_call('api/users/register.php', ['json' => $body])
            : wallos_http_call('api/admin/add_user.php', ['json' => $body + ['current_password' => 'secret-admin'], 'key' => 'key-admin']);
        assert_same(true, $response['success'] ?? null, "$name: account made");
        assert_same($stored[$name], $db->querySingle("SELECT username FROM user WHERE email = 'accent$i@example.test'"), "$name: stored escaped, once");
    }

    // How accounts made before this were stored: escaped twice, and before that as typed.
    foreach (["Zoë O'Hara" => 'Zo&euml; O&amp;#039;Hara', 'A&B' => 'A&B'] as $name => $old) {
        $id = 900 + count($stored);
        wallos_test_create_user($db, $id, $old);
        $db->exec("UPDATE user SET password = '" . password_hash($password, PASSWORD_DEFAULT) . "', language = 'en' WHERE id = $id");
        $db->exec("INSERT INTO settings (user_id) VALUES ($id)");
        $stored[$name] = $old;
    }

    foreach ($stored as $name => $storedName) {
        $db->exec('DELETE FROM login_attempts');
        [$response] = wallos_http_call('api/users/login.php', ['json' => ['username' => $name, 'password' => $password]]);
        assert_same($storedName, $response['username'] ?? null, "$name: signs in through the API");
        [$response] = wallos_http_call('api/users/login.php', ['json' => ['username' => $name, 'password' => 'wrong']]);
        assert_same('invalid_login', $response['code'] ?? null, "$name: not with a wrong password");

        $cookie = wallos_web_login($name, $password);
        assert_true($cookie !== null, "$name: signs in on the login page");
        [$response] = wallos_http_call('endpoints/subscriptions/export.php', ['headers' => [(string) $cookie]]);
        assert_same(true, $response['success'] ?? null, "$name: and stays signed in");

        [$response] = wallos_http_call('api/users/register.php', ['json' => ['username' => $name, 'email' => 'again@example.test'] + $account]);
        assert_same('username_exists', $response['code'] ?? null, "$name: taken");
    }

    // An older account's email, escaped twice as well.
    $db->exec("UPDATE user SET email = 'o&amp;#039;hara@example.test' WHERE id = 902");
    [$response] = wallos_http_call('api/users/register.php', ['json' => ['username' => 'someone', 'email' => "o'hara@example.test"] + $account]);
    assert_same('email_exists', $response['code'] ?? null, 'the email of an older account is taken');

    $db->exec('DELETE FROM login_attempts');
    foreach (['household', 'categories', 'payment_methods', 'currencies', 'settings', 'login_tokens'] as $table) {
        $db->exec("DELETE FROM $table WHERE user_id > 2");
    }
    $db->exec('DELETE FROM user WHERE id > 2');
    $db->exec("UPDATE admin SET registrations_open = $had, max_users = $hadMax");
});
