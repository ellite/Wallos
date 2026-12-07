<?php
require_once WALLOS_ROOT . '/includes/user_data_transfer.php';

function wallos_transfer_fixture()
{
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    wallos_test_create_user($db, 2, 'bob');
    $dirs = [];
    foreach (['source', 'target'] as $name) {
        $dirs[$name] = WALLOS_TEST_TMP . '/' . $name . '-' . uniqid('', true);
        mkdir($dirs[$name], 0700, true);
    }
    $image = imagecreatetruecolor(4, 4);
    imagepng($image, $dirs['source'] . '/netflix.png');

    $usd = wallos_test_currency_id(1, 1);
    $db->exec("INSERT INTO categories (id, name, user_id) VALUES (500, 'Fun &amp; Games', 1)");
    $db->exec("INSERT INTO household (id, name, email, user_id) VALUES (500, 'Ana', 'ana@example.com', 1)");
    $db->exec("INSERT INTO folders (id, name, color, \"order\", user_id) VALUES (500, 'Media', '#112233', 1, 1)");
    $db->exec("INSERT INTO payment_methods (id, name, icon, user_id) VALUES (500, 'Card', 'images/uploads/icons/creditcard.png', 1)");
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, start_date, anchor_date, cycle, frequency,
        notes, url, payment_method_id, payer_user_id, category_id, folder_id, logo, inactive, notify)
        VALUES (500, 1, 'Netflix &quot;HD&quot;', 12.5, $usd, '2027-02-28', '2027-01-31', '2027-01-31', 3, 1,
        '**bold** <x>', 'https://example.com/?a=1&amp;b=2', 500, 500, 500, 500, 'netflix.png', 0, 1)");
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, replacement_subscription_id)
        VALUES (501, 1, 'Old', 5, $usd, '2027-03-01', 3, 1, 1, 500)");
    saveSubscriptionPayers($db, 500, [500]);
    saveSubscriptionCategories($db, 500, [500]);

    return [$db, $dirs];
}

wallos_test('data export imports into another account with new ids, and a second import adds nothing', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $json = json_encode(wallos_export_user_data($db, 1, $dirs['source']));
    assert_contains('Netflix \"HD\"', $json, 'the file holds plain text');
    assert_not_contains('api_key', $json, 'no credentials exported');

    $summary = wallos_import_user_data($db, 2, $json, $dirs['target']);
    assert_same(2, $summary['added']['subscriptions'], 'both added');
    assert_same(0, $summary['added']['currencies'], 'currencies matched by code');

    $copy = $db->querySingle("SELECT * FROM subscriptions WHERE user_id = 2 AND name LIKE 'Netflix%'", true);
    assert_same('Netflix &quot;HD&quot;', $copy['name'], 'escaped again on the way in');
    assert_same('**bold** <x>', $copy['notes'], 'markdown notes kept raw');
    assert_same('https://example.com/?a=1&amp;b=2', $copy['url'], 'url round-trips');
    assert_same('2027-01-31', $copy['anchor_date'], 'anchor kept');
    assert_same(wallos_test_currency_id(2, 1), $copy['currency_id'], 'currency remapped');
    foreach (['categories' => 'category_id', 'household' => 'payer_user_id', 'folders' => 'folder_id', 'payment_methods' => 'payment_method_id'] as $table => $column) {
        assert_same(2, $db->querySingle("SELECT user_id FROM $table WHERE id = " . (int) $copy[$column]), "$column points at the target's row");
    }
    assert_same(1, $db->querySingle("SELECT COUNT(*) FROM subscription_payers WHERE subscription_id = {$copy['id']}"), 'payer link');
    assert_same(1, $db->querySingle("SELECT COUNT(*) FROM subscription_categories WHERE subscription_id = {$copy['id']}"), 'category link');
    assert_same($copy['id'], $db->querySingle("SELECT replacement_subscription_id FROM subscriptions WHERE user_id = 2 AND name = 'Old'"), 'replacement remapped');
    assert_true($copy['logo'] !== 'netflix.png' && is_file($dirs['target'] . '/' . $copy['logo']), 'logo written under a new name');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE user_id = 1'), 'source untouched');

    $again = wallos_import_user_data($db, 2, $json, $dirs['target']);
    assert_same(0, array_sum($again['added']), 'nothing added twice');
    assert_same(2, $again['skipped_subscriptions'], 'both recognised');
});

wallos_test('new currencies are rebased onto the importing account\'s main currency', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $data = ['format' => 'wallos-user-data', 'version' => 1, 'currencies' => [
        ['id' => 1, 'name' => 'Euro', 'symbol' => 'E', 'code' => 'EUR', 'rate' => 0.5],
        ['id' => 2, 'name' => 'Test', 'symbol' => 'T', 'code' => 'TST', 'rate' => 2],
    ]];
    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    assert_equals(4.0, (float) $db->querySingle("SELECT rate FROM currencies WHERE user_id = 2 AND code = 'TST'"), 'rate relative to EUR');
});

wallos_test('a bad import changes nothing and leaves no files', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $good = json_decode(json_encode(wallos_export_user_data($db, 1, $dirs['source'])), true);
    $count = fn() => $db->querySingle('SELECT (SELECT COUNT(*) FROM subscriptions) + (SELECT COUNT(*) FROM categories) + (SELECT COUNT(*) FROM folders)');
    $before = $count();

    $cases = [
        'bad date in the last record' => function (&$d) { $d['subscriptions'][1]['next_payment'] = 'soon'; },
        'reference outside the file' => function (&$d) { $d['subscriptions'][1]['folder_id'] = 99999; },
        'another account\'s currency id' => function (&$d) { $d['subscriptions'][0]['currency_id'] = wallos_test_currency_id(1, 0) + 12345; },
        'not an image' => function (&$d) { $d['images']['netflix.png'] = base64_encode('<?php echo 1;'); },
        'future version' => function (&$d) { $d['version'] = 2; },
        'duplicate id' => function (&$d) { $d['subscriptions'][1]['id'] = $d['subscriptions'][0]['id']; },
    ];
    foreach ($cases as $label => $break) {
        $data = $good;
        $break($data);
        try {
            wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
            assert_true(false, "accepted: $label");
        } catch (WallosImportException $error) {
            assert_true(true, $label);
        }
        assert_same($before, $count(), "nothing written: $label");
        assert_same([], glob($dirs['target'] . '/*'), "no files left: $label");
    }
});

wallos_test('imported text cannot carry markup, script links or file paths', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $data = ['format' => 'wallos-user-data', 'version' => 1,
        'currencies' => [['id' => 1, 'name' => 'Euro', 'symbol' => 'E', 'code' => 'EUR', 'rate' => 1]],
        'categories' => [['id' => 1, 'name' => '<script>alert(1)</script>']],
        'payment_methods' => [['id' => 1, 'name' => 'Evil', 'icon' => '../../db/wallos.db']],
        'subscriptions' => [['id' => 1, 'name' => '<img src=x onerror=alert(1)>', 'price' => 1, 'currency_id' => 1, 'cycle' => 3,
            'frequency' => 1, 'next_payment' => '2027-01-01', 'url' => 'javascript:alert(1)', 'logo' => '../../index.php']],
    ];
    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    $row = $db->querySingle('SELECT name, url, logo FROM subscriptions WHERE user_id = 2', true);
    assert_not_contains('<img', $row['name'], 'name escaped');
    assert_same('', $row['url'], 'script url dropped');
    assert_same('', $row['logo'], 'logo path ignored');
    assert_same(0, $db->querySingle("SELECT COUNT(*) FROM categories WHERE name LIKE '%<script%'"), 'category escaped');
    assert_same('', $db->querySingle("SELECT icon FROM payment_methods WHERE user_id = 2 AND name = 'Evil'"), 'icon path ignored');
});

wallos_test('API export and import work with an API key', function () {
    [$file, $db] = wallos_api_fixture();
    wallos_api_add_subscription($file);
    $data = wallos_api_call($file, 'data/export_data.php', ['api_key' => 'key-alice'])['data'] ?? null;
    assert_same(1, count($data['subscriptions'] ?? []), 'exported');
    $response = wallos_api_call($file, 'data/import_data.php', ['api_key' => 'key-bob', 'data' => json_encode($data)]);
    assert_same(1, $response['added']['subscriptions'] ?? null, 'imported');
    $response = wallos_api_call($file, 'data/import_data.php', ['api_key' => 'nope', 'data' => json_encode($data)]);
    assert_same(false, $response['success'] ?? null, 'bad key refused');
});

require_once __DIR__ . '/api_folders_actions_test.php';

wallos_test('budgets move to an account without one, converted, and never overwrite', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $db->exec("UPDATE user SET budget = 100, period_budget = 50, budget_period_type = 'weekly', budget_period_anchor_date = '2027-01-04' WHERE id = 1");
    $data = wallos_export_user_data($db, 1, $dirs['source']);

    // Bob's main currency is the file's USD, worth 1.1 per EUR.
    $db->exec('UPDATE user SET main_currency = ' . wallos_test_currency_id(2, 1) . ' WHERE id = 2');
    $summary = wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    assert_same(true, $summary['budget_imported'], 'imported');
    $row = $db->querySingle('SELECT budget, period_budget, budget_period_type, budget_period_anchor_date FROM user WHERE id = 2', true);
    assert_equals(110.0, (float) $row['budget'], 'monthly budget converted');
    assert_equals(55.0, (float) $row['period_budget'], 'period budget converted');
    assert_same(['weekly', '2027-01-04'], [$row['budget_period_type'], $row['budget_period_anchor_date']], 'period kept');

    $db->exec('UPDATE user SET budget = 7 WHERE id = 2');
    $summary = wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    assert_same(false, $summary['budget_imported'], 'existing budget kept');
    assert_equals(7.0, (float) $db->querySingle('SELECT budget FROM user WHERE id = 2'), 'unchanged');
});

wallos_test('recorded costs travel with the data, one per day', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $usd = wallos_test_currency_id(1, 1);
    $db->exec("INSERT INTO total_yearly_cost (user_id, date, cost, currency) VALUES (1, '2027-01-04', 150, $usd), (1, '2027-01-11', 180, $usd)");
    $db->exec("INSERT INTO total_yearly_cost (user_id, date, cost, currency) VALUES (2, '2027-01-04', 1, " . wallos_test_currency_id(2, 1) . ")");
    $json = json_encode(wallos_export_user_data($db, 1, $dirs['source']));

    wallos_import_user_data($db, 2, $json, $dirs['target']);
    wallos_import_user_data($db, 2, $json, $dirs['target']);

    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM total_yearly_cost WHERE user_id = 2'), 'a day already there is kept');
    assert_same(wallos_test_currency_id(2, 1), (int) $db->querySingle("SELECT currency FROM total_yearly_cost WHERE user_id = 2 AND date = '2027-01-11'"), 'currency remapped');
});
