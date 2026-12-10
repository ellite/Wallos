<?php
/*
  On a demo instance (DEMO_MODE) the sign-in is public. The web pages refuse what
  would lock the others out or wipe the demo, but the app only uses the API, so
  the API has to refuse it too.
*/

$demo = ['DEMO_MODE' => 'true'];

wallos_test('demo mode: the API refuses what would lock out or wipe the demo', function () use ($demo) {
    $db = wallos_http_app($demo)['db'];
    $call = fn($path, $fields = []) => wallos_http_call($path, ['form' => ['api_key' => 'key-bob', 'current_password' => 'secret-bob'] + $fields, 'env' => $demo]);

    $refused = [
        'api/users/delete_account.php' => [],
        'api/users/regenerate_api_key.php' => [],
        'api/users/set_totp.php' => ['action' => 'generate'],
        'api/data/import_data.php' => ['data' => '{}'],
    ];
    foreach ($refused as $path => $fields) {
        [$response, , $status] = $call($path, $fields);
        assert_same(403, $status, "$path is refused with 403");
        assert_same(false, $response['success'] ?? null, "$path is refused");
        assert_same('demo_mode', $response['code'] ?? null, "$path says why");
    }

    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM user WHERE id = 2'), 'the account is still there');
    assert_same('key-bob', $db->querySingle('SELECT api_key FROM user WHERE id = 2'), 'the key is unchanged');
    assert_same(0, (int) $db->querySingle('SELECT totp_enabled FROM user WHERE id = 2'), 'two-factor is still off');
});

wallos_test('demo mode: the administrator endpoints that change or run something are refused', function () use ($demo) {
    $call = fn($path) => wallos_http_call($path, ['form' => ['api_key' => 'key-admin', 'current_password' => 'secret-admin'], 'env' => $demo]);

    foreach (['add_user', 'delete_user', 'backup', 'restore', 'set_admin_settings', 'set_disable_password_login',
              'set_oidc_settings', 'delete_unused_logos', 'run_job', 'test_smtp'] as $endpoint) {
        [$response, , $status] = $call("api/admin/$endpoint.php");
        assert_same(403, $status, "$endpoint is refused with 403");
        assert_same('demo_mode', $response['code'] ?? null, "$endpoint says why");
    }
});

wallos_test('demo mode: reading and the everyday changes still work', function () use ($demo) {
    [$response] = wallos_http_call('api/users/get_user.php?api_key=key-bob', ['env' => $demo]);
    assert_same(true, $response['success'] ?? null, 'the profile can be read');
    [$response] = wallos_http_call('api/users/set_profile.php', ['form' => ['firstname' => 'Robert'], 'key' => 'key-bob', 'env' => $demo]);
    assert_same(true, $response['success'] ?? null, 'the profile can be changed');
    [$response] = wallos_http_call('api/data/export_data.php?api_key=key-bob', ['env' => $demo]);
    assert_same(true, $response['success'] ?? null, 'the data can be exported');
});

wallos_test('without demo mode the same endpoints are not refused for that reason', function () {
    [$response, , $status] = wallos_http_call('api/users/delete_account.php', ['form' => ['api_key' => 'key-bob', 'current_password' => 'wrong']]);
    assert_true(($response['code'] ?? null) !== 'demo_mode', 'not a demo refusal');
    assert_true($status !== 403 || ($response['code'] ?? null) !== 'demo_mode', 'status not from the demo guard');
    assert_same(1, wallos_http_app()['db']->querySingle('SELECT COUNT(*) FROM user WHERE id = 2'), 'and the wrong password deleted nothing');
});
