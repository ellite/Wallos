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
