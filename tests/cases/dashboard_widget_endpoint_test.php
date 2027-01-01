<?php

require_once WALLOS_ROOT . '/includes/dashboard_widget_layout.php';
require_once __DIR__ . '/api_bridge_test.php';

function dashboard_widget_test_session($userId)
{
    $root = wallos_http_app()['root'];
    file_put_contents("$root/_test_dashboard_session.php", <<<'CODE'
<?php
require __DIR__ . '/includes/connect_endpoint_crontabs.php';
require __DIR__ . '/includes/session_identity.php';
require __DIR__ . '/libs/csrf.php';

$id = (int) $_GET['id'];
if ($id > 0) {
    $_SESSION = ['loggedin' => true, 'userId' => $id, 'username' => $id === 1 ? 'admin' : 'bob'];
    wallos_session_bind_credentials($db);
}

echo json_encode(['csrf' => generate_csrf_token()]);
CODE
    );

    [$body, $headers] = wallos_http_call('_test_dashboard_session.php?id=' . $userId);
    preg_match('/^Set-Cookie: ([^;]+)/mi', $headers, $cookie);

    return ['Cookie: ' . $cookie[1], 'X-CSRF-Token: ' . $body['csrf']];
}

wallos_test('dashboard widget endpoint validates requests and saves only for the signed-in account', function () {
    $db = wallos_http_app()['db'];
    $db->exec('INSERT INTO settings (user_id)
        SELECT id FROM user WHERE id IN (1, 2) AND id NOT IN (SELECT user_id FROM settings WHERE user_id IS NOT NULL)');

    $path = 'endpoints/settings/dashboard_widgets.php';
    $widgets = array_map(fn($id) => ['widget_id' => $id, 'enabled' => $id !== 'upcoming'],
        array_reverse(array_keys(DASHBOARD_WIDGET_TITLES)));
    $payload = ['widgets' => $widgets];

    [$cookie, $csrf] = dashboard_widget_test_session(1);
    $bob = dashboard_widget_test_session(2);
    $anonymous = dashboard_widget_test_session(0);
    $saved = fn($id) => $db->querySingle('SELECT dashboard_widget_layout FROM settings WHERE user_id = ' . (int) $id);
    $bobLayout = $saved(2);

    foreach ([
        [405, ['headers' => [$cookie, $csrf]]],
        [401, ['json' => $payload, 'headers' => $anonymous]],
        [403, ['json' => $payload, 'headers' => [$cookie]]],
        [403, ['json' => $payload, 'headers' => [$cookie, $bob[1]]]],
        [400, ['json' => ['widgets' => array_slice($widgets, 1)], 'headers' => [$cookie, $csrf]]],
    ] as [$expected, $options]) {
        [$body, , $status] = wallos_http_call($path, $options);
        assert_same($expected, $status, 'refused request status');
        assert_same(false, $body['success'] ?? null, 'refused request body');
    }
    assert_same(null, $saved(1), 'refusals leave the layout unset');

    [$body, , $status] = wallos_http_call($path, ['json' => $payload + ['user_id' => 2], 'headers' => [$cookie, $csrf]]);
    assert_same(200, $status, 'valid save');
    assert_same(true, $body['success'] ?? null, 'success body');
    assert_same($widgets, json_decode($saved(1), true), 'order and visibility saved for the session account');
    assert_same($bobLayout, $saved(2), 'a user ID in the request cannot change the other account');

    $bobWidgets = array_reverse($widgets);
    [$body] = wallos_http_call($path, ['json' => ['widgets' => $bobWidgets], 'headers' => $bob]);
    assert_same(true, $body['success'] ?? null, 'second account can save its own layout');
    assert_same($bobWidgets, json_decode($saved(2), true), 'second account order saved');
    assert_same($widgets, json_decode($saved(1), true), 'first account order preserved');

    [$body] = wallos_http_call('api/settings/set_settings.php', ['form' => [
        'api_key' => 'key-admin',
        'upcoming_payments_limit' => '10',
        'dashboard_widget_layout' => '[]',
    ]]);
    assert_same(true, $body['success'] ?? null, 'a supported settings API write still works');

    [$body] = wallos_http_call('api/settings/get_settings.php', ['form' => ['api_key' => 'key-admin']]);
    assert_same(10, $body['settings']['upcoming_payments_limit'] ?? null, 'supported setting still returned');
    assert_true(is_array($body['settings'] ?? null) && !array_key_exists('dashboard_widget_layout', $body['settings']),
        'the API response excludes the internal layout');
    assert_same($widgets, json_decode($saved(1), true), 'settings API writes preserve the dashboard layout');
});

wallos_test('the dashboard layout can be read and saved with an API key', function () {
    $db = wallos_http_app()['db'];
    $db->exec('UPDATE settings SET dashboard_widget_layout = NULL');
    $read = fn($key) => wallos_http_call('api/settings/get_settings.php', ['form' => ['api_key' => $key]])[0]['settings']['dashboard_widgets'] ?? 'unset';
    assert_same('unset', $read('key-bob'), 'null until one is saved');

    $widgets = [];
    foreach (array_reverse(array_keys(DASHBOARD_WIDGET_TITLES)) as $id) {
        $widgets[] = ['widget_id' => $id, 'enabled' => $id !== 'ai'];
    }
    [$response] = wallos_http_call('api/settings/set_dashboard_widgets.php', ['json' => ['api_key' => 'key-bob', 'widgets' => $widgets]]);
    assert_same(true, $response['success'] ?? null, 'saved');
    assert_same($widgets, $read('key-bob'), 'read back in the saved order');
    assert_same('unset', $read('key-admin'), 'and only for that account');
    [$response] = wallos_http_call('api/settings/set_dashboard_widgets.php', ['json' => ['api_key' => 'wrong', 'widgets' => $widgets]]);
    assert_same(false, $response['success'] ?? null, 'a wrong key saves nothing');
});
