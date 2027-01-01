<?php
require_once __DIR__ . '/api_bridge_test.php';

wallos_test('API key headers: Bearer and X-API-Key work on the older endpoints too', function () {
    $db = wallos_http_app()['db'];

    // A read endpoint that used to take the key from the query only.
    [$response] = wallos_http_call('api/categories/get_categories.php', ['headers' => ['Authorization: Bearer key-bob']]);
    assert_same(true, $response['success'] ?? null, 'Bearer key accepted for a read');
    [$response] = wallos_http_call('api/categories/get_categories.php', ['headers' => ['X-API-Key: key-bob']]);
    assert_same(true, $response['success'] ?? null, 'X-API-Key accepted for a read');
    [$response] = wallos_http_call('api/categories/get_categories.php', ['headers' => ['Authorization: bearer key-bob']]);
    assert_same(true, $response['success'] ?? null, 'the Bearer scheme is case-insensitive');

    // A write endpoint that used to take the key from the form body only,
    // which is the case from the issue: no api_key field is sent at all.
    [$response] = wallos_http_call('api/categories/set_categories.php', [
        'form' => ['action' => 'add', 'name' => 'Header key category'],
        'headers' => ['Authorization: Bearer key-bob'],
    ]);
    assert_same(true, $response['success'] ?? null, 'Bearer key accepted for a write');
    assert_same(2, $db->querySingle("SELECT user_id FROM categories WHERE name = 'Header key category'"), 'written for the key owner');

    // The shared-helper and bridge endpoints take Bearer as well.
    [$response] = wallos_http_call('api/folders/get_folders.php', ['headers' => ['Authorization: Bearer key-bob']]);
    assert_same(true, $response['success'] ?? null, 'Bearer key accepted by a helper endpoint');
    [$response] = wallos_http_call('api/users/get_calendar_token.php', [
        'json' => [],
        'headers' => ['Authorization: Bearer key-bob'],
    ]);
    assert_same(true, $response['success'] ?? null, 'Bearer key accepted by a bridge endpoint');

    // And the admin endpoints, which have their own shared include.
    [$response] = wallos_http_call('api/admin/delete_unused_logos.php', [
        'form' => [],
        'headers' => ['Authorization: Bearer key-admin'],
    ]);
    assert_same(true, $response['success'] ?? null, 'Bearer key accepted for an admin endpoint');
    [$response] = wallos_http_call('api/admin/delete_unused_logos.php', [
        'form' => [],
        'headers' => ['Authorization: Bearer key-bob'],
    ]);
    assert_same(false, $response['success'] ?? null, 'a non-admin Bearer key is still refused');
});

wallos_test('API key headers: which key counts, and a malformed header is not one', function () {
    // A login proxy's own Bearer token must not displace the key a client sends
    [$response] = wallos_http_call('api/categories/get_categories.php?api_key=key-bob', ['headers' => ['Authorization: Bearer proxy.jwt.token']]);
    assert_same(true, $response['success'] ?? null, 'the query key counts beside a Bearer token');
    [$response] = wallos_http_call('api/categories/set_categories.php', [
        'form' => ['api_key' => 'key-bob', 'action' => 'add', 'name' => 'Proxy category'],
        'headers' => ['Authorization: Bearer proxy.jwt.token'],
    ]);
    assert_same(true, $response['success'] ?? null, 'and so does the form key');
    // X-API-Key is meant for us, so a wrong one is refused
    [$response] = wallos_http_call('api/categories/get_categories.php?api_key=key-bob', ['headers' => ['X-API-Key: wrong']]);
    assert_same(false, $response['success'] ?? null, 'wrong X-API-Key refused despite a valid query key');

    // X-API-Key wins over Authorization when both are sent.
    [$response] = wallos_http_call('api/categories/get_categories.php', [
        'headers' => ['X-API-Key: key-bob', 'Authorization: Bearer wrong'],
    ]);
    assert_same(true, $response['success'] ?? null, 'X-API-Key takes precedence over Authorization');

    // Other schemes, and a Bearer value with a space in it, carry no key,
    // so the parameter key still applies.
    [$response] = wallos_http_call('api/categories/get_categories.php?api_key=key-bob', ['headers' => ['Authorization: Basic a2V5LWJvYg==']]);
    assert_same(true, $response['success'] ?? null, 'Basic authorization is ignored');
    [$response] = wallos_http_call('api/categories/get_categories.php?api_key=key-bob', ['headers' => ['Authorization: Bearer two words']]);
    assert_same(true, $response['success'] ?? null, 'a Bearer value with a space is ignored, not truncated');
    [$response] = wallos_http_call('api/categories/get_categories.php', ['headers' => ['Authorization: Bearer']]);
    assert_same(false, $response['success'] ?? null, 'an empty Bearer value is refused');
});
