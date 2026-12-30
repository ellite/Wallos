<?php
function wallos_api_call($databaseFile, $endpoint, $post)
{
    $script = <<<'CODE'
chdir($argv[1] . '/api/' . dirname($argv[4]));
$db = new SQLite3($argv[2]);
$_POST = $_REQUEST = json_decode($argv[3], true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$source = file_get_contents(basename($argv[4]));
$source = str_replace("require_once '../../includes/connect_endpoint.php';", '', $source);
eval('?>' . $source);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($databaseFile)
        . ' ' . escapeshellarg(json_encode($post)) . ' ' . escapeshellarg($endpoint));

    return json_decode((string) $output, true);
}

function wallos_api_fixture()
{
    $file = wallos_test_database();
    $db = new SQLite3($file);
    foreach ([1 => 'alice', 2 => 'bob'] as $id => $name) {
        wallos_test_create_user($db, $id, $name);
        $db->exec("UPDATE user SET api_key='key-$name' WHERE id=$id");
    }

    return [$file, $db];
}

function wallos_api_add_subscription($file, $extra = [])
{
    $response = wallos_api_call($file, 'subscriptions/set_subscriptions.php', $extra + [
        'api_key' => 'key-alice', 'action' => 'add', 'name' => 'Service', 'price' => '10',
        'currency_id' => wallos_test_currency_id(1, 0), 'cycle' => '3', 'frequency' => '1',
        'next_payment' => '2020-01-15', 'auto_renew' => '0',
    ]);

    return $response['subscriptionId'] ?? $response;
}

wallos_test('API folders: add, edit, sort, assign and delete, scoped to the owner', function () {
    [$file, $db] = wallos_api_fixture();
    $alice = ['api_key' => 'key-alice'];
    $bob = ['api_key' => 'key-bob'];
    $set = 'folders/set_folders.php';

    $first = wallos_api_call($file, $set, $alice + ['action' => 'add', 'name' => 'Work'])['folderId'] ?? 0;
    $second = wallos_api_call($file, $set, $alice + ['action' => 'add', 'name' => 'Home', 'color' => '#000000'])['folderId'] ?? 0;
    assert_true($first > 0 && $second > 0, 'folders created');

    foreach ([['action' => 'edit', 'id' => $first, 'name' => 'Mine'], ['action' => 'delete', 'id' => $first]] as $request) {
        assert_same(false, wallos_api_call($file, $set, $bob + $request)['success'] ?? null, 'other user refused: ' . $request['action']);
    }
    assert_same(false, wallos_api_call($file, $set, $alice + ['action' => 'edit', 'id' => $first, 'color' => 'red'])['success'] ?? null, 'bad color refused');

    wallos_api_call($file, $set, $alice + ['action' => 'edit', 'id' => $first, 'color' => '#111111']);
    assert_same('Work', $db->querySingle("SELECT name FROM folders WHERE id=$first"), 'partial edit keeps the name');

    wallos_api_call($file, $set, $alice + ['action' => 'sort', 'ids' => "$second,$first"]);

    $id = wallos_api_add_subscription($file, ['folder_id' => $first]);
    $list = wallos_api_call($file, 'folders/get_folders.php', $alice)['folders'] ?? [];
    assert_same([$second, $first], array_column($list, 'id'), 'sort order applied');
    assert_same([0, 1], array_column($list, 'count'), 'subscription counted in its folder');
    assert_same([], wallos_api_call($file, 'folders/get_folders.php', $bob)['folders'] ?? null, 'folders are private');

    $edit = $alice + ['action' => 'edit', 'id' => $id];
    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['price' => '12']);
    assert_same($first, $db->querySingle("SELECT folder_id FROM subscriptions WHERE id=$id"), 'edit without folder_id keeps it');
    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['folder_id' => '0']);
    assert_same(null, $db->querySingle("SELECT folder_id FROM subscriptions WHERE id=$id"), 'folder_id 0 clears it');

    $foreign = wallos_api_call($file, $set, $bob + ['action' => 'add', 'name' => 'Bob'])['folderId'];
    $response = wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['folder_id' => $foreign]);
    assert_same(false, $response['success'] ?? null, 'another user\'s folder refused');

    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['folder_id' => $second]);
    wallos_api_call($file, $set, $alice + ['action' => 'delete', 'id' => $second]);
    assert_same(null, $db->querySingle("SELECT folder_id FROM subscriptions WHERE id=$id"), 'deleting a folder detaches');
    assert_same(1, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE id=$id"), 'and keeps the subscription');
});

wallos_test('API subscription actions: clone, renew, unmark paid and bulk edit, scoped to the owner', function () {
    [$file, $db] = wallos_api_fixture();
    $id = wallos_api_add_subscription($file);
    $alice = ['api_key' => 'key-alice', 'id' => $id];
    $bob = ['api_key' => 'key-bob', 'id' => $id];

    $db->exec("UPDATE subscriptions SET paid_at='2020-01-01' WHERE id=$id");
    foreach (['clone', 'renew', 'unmark_paid'] as $action) {
        assert_same(false, wallos_api_call($file, "subscriptions/$action.php", $bob)['success'] ?? null, "other user refused: $action");
        assert_same(false, wallos_api_call($file, "subscriptions/$action.php", ['api_key' => 'wrong', 'id' => $id])['success'] ?? null, "bad key refused: $action");
    }
    assert_same('2020-01-15', $db->querySingle("SELECT next_payment FROM subscriptions WHERE id=$id"), 'untouched');

    assert_same(true, wallos_api_call($file, 'subscriptions/unmark_paid.php', $alice)['success'] ?? null, 'unmarked');
    assert_same(null, $db->querySingle("SELECT paid_at FROM subscriptions WHERE id=$id"), 'paid date cleared');

    assert_same(true, wallos_api_call($file, 'subscriptions/renew.php', $alice)['success'] ?? null, 'renewed');
    assert_true($db->querySingle("SELECT next_payment FROM subscriptions WHERE id=$id") >= date('Y-m-d'), 'next payment moved forward');

    $copy = wallos_api_call($file, 'subscriptions/clone.php', $alice)['subscriptionId'] ?? 0;
    assert_true($copy > 0 && $copy !== $id, 'cloned');

    $bulk = 'subscriptions/bulk_edit.php';
    $both = ['ids' => "$id,$copy"];
    assert_same(false, wallos_api_call($file, $bulk, ['api_key' => 'key-bob', 'action' => 'delete'] + $both)['success'] ?? null, 'bulk refuses foreign ids');
    assert_same(false, wallos_api_call($file, $bulk, ['api_key' => 'key-alice', 'action' => 'set_notify_days'] + $both)['success'] ?? null, 'value required');
    $response = wallos_api_call($file, $bulk, ['api_key' => 'key-alice', 'action' => 'set_notify_days', 'value' => '3'] + $both);
    assert_same(2, $response['count'] ?? null, 'both updated');
    assert_same(2, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE notify_days_before='[3]'"), 'value stored');
    wallos_api_call($file, $bulk, ['api_key' => 'key-alice', 'action' => 'delete'] + $both);
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE user_id=1'), 'bulk deleted');
});

wallos_test('cloning keeps the themed logo variant', function () {
    require_once WALLOS_ROOT . '/includes/subscription_actions.php';
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, logo, logo_text_color, logo_variant)
        VALUES (900, 1, 'Themed', 1, 1, '2027-01-01', 3, 1, 'a.png', 'dark', 'a-variant.png'),
               (901, 1, 'Plain', 1, 1, '2027-01-01', 3, 1, 'b.png', NULL, NULL)");

    foreach ([900 => ['a.png', 'dark', 'a-variant.png'], 901 => ['b.png', null, null]] as $id => $expected) {
        $copy = wallos_clone_subscription($db, 1, $id);
        $row = $db->querySingle('SELECT logo, logo_text_color, logo_variant FROM subscriptions WHERE id = ' . (int) $copy, true);
        assert_same($expected, array_values($row), "logo fields of the copy of $id");
    }
});

wallos_test('API: a logo can be removed, and an export can leave the images out', function () {
    [$file, $db] = wallos_api_fixture();
    $id = wallos_api_add_subscription($file);
    $db->exec("UPDATE subscriptions SET logo='mine.png', logo_variant='mine-variant.png', logo_text_color='dark' WHERE id=$id");
    $edit = ['api_key' => 'key-alice', 'action' => 'edit', 'id' => $id];

    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['price' => '11']);
    assert_same('mine.png', $db->querySingle("SELECT logo FROM subscriptions WHERE id=$id"), 'an ordinary edit keeps the logo');
    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['remove_logo' => '1']);
    assert_same('', $db->querySingle("SELECT logo FROM subscriptions WHERE id=$id"), 'logo removed');
    assert_same(null, $db->querySingle("SELECT logo_variant FROM subscriptions WHERE id=$id"), 'with its variant');

    $data = wallos_api_call($file, 'data/export_data.php', ['api_key' => 'key-alice', 'images' => '0'])['data'] ?? [];
    assert_same([], $data['images'] ?? null, 'no images embedded');
    assert_same($id, $data['subscriptions'][0]['id'] ?? null, 'records are there');
});

wallos_test('API: adding with an empty payment method means none, as editing does', function () {
    [$file, $db] = wallos_api_fixture();
    $id = wallos_api_add_subscription($file, ['payment_method_id' => '']);
    assert_true(is_numeric($id), 'accepted');
    assert_same(null, $db->querySingle('SELECT payment_method_id FROM subscriptions WHERE id = ' . (int) $id), 'stored as none');
});

wallos_test('API: setting a period budget leaves the rest of the period alone', function () {
    [$file, $db] = wallos_api_fixture();
    $set = fn($fields) => wallos_api_call($file, 'users/set_budget.php', $fields + ['api_key' => 'key-alice']);
    $row = fn() => array_values($db->querySingle('SELECT period_budget, budget_period_type, budget_period_anchor_date,
        budget_period_second_day, use_custom_period FROM user WHERE id = 1', true));

    $set(['budget_period_type' => 'semimonthly', 'budget_period_anchor_date' => '2027-01-05',
        'budget_period_second_day' => '20', 'use_custom_period' => '1']);
    $set(['period_budget' => '75']);
    assert_equals([75.0, 'semimonthly', '2027-01-05', 20, 1], $row(), 'only the amount changed');
    $set(['use_custom_period' => '0']);
    assert_equals([75.0, 'semimonthly', '2027-01-05', 20, 0], $row(), 'only the option changed');
});

wallos_test('changing the main currency restates the rates against it', function () {
    require_once WALLOS_ROOT . '/includes/currency_rates.php';
    [$file, $db] = wallos_api_fixture();
    $first = wallos_test_currency_id(1, 0);
    $second = wallos_test_currency_id(1, 1);
    $db->exec("UPDATE currencies SET rate = 1 WHERE id = $first");
    $db->exec("UPDATE currencies SET rate = 4 WHERE id = $second");
    $other = $db->querySingle('SELECT rate FROM currencies WHERE id = ' . wallos_test_currency_id(2, 1));

    wallos_rebase_currency_rates($db, 1, $second);
    assert_equals(1.0, (float) $db->querySingle("SELECT rate FROM currencies WHERE id = $second"), 'the new main currency');
    assert_equals(0.25, (float) $db->querySingle("SELECT rate FROM currencies WHERE id = $first"), 'the old one');
    assert_equals($other, $db->querySingle('SELECT rate FROM currencies WHERE id = ' . wallos_test_currency_id(2, 1)), 'another user is untouched');
});
