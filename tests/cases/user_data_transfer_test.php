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

wallos_test('data export replaces another account\'s data, with new ids, and importing twice changes nothing more', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $json = json_encode(wallos_export_user_data($db, 1, $dirs['source']));
    assert_contains('Netflix \"HD\"', $json, 'the file holds plain text');
    assert_not_contains('api_key', $json, 'no credentials exported');

    $usd = wallos_test_currency_id(2, 1);
    $db->exec("INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cycle, frequency, logo)
        VALUES (2, 'Bob only', 1, $usd, '2027-01-01', 3, 1, 'bobs.png')");
    file_put_contents($dirs['target'] . '/bobs.png', 'x');
    $db->exec("INSERT INTO categories (name, user_id, \"order\") VALUES ('Placeholder', 2, 1), ('Bob stuff', 2, 2)");
    $db->exec("INSERT INTO household (name, email, user_id) VALUES ('bob', '', 2)");
    $keptCategory = $db->querySingle('SELECT MIN(id) FROM categories WHERE user_id = 2');
    $keptMember = $db->querySingle('SELECT MIN(id) FROM household WHERE user_id = 2');

    $summary = wallos_import_user_data($db, 2, $json, $dirs['target']);
    assert_same(2, $summary['added']['subscriptions'], 'both added');
    assert_same(1, $summary['removed_subscriptions'], 'what was there is gone');
    assert_same(0, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE user_id = 2 AND name = 'Bob only'"), 'replaced');
    assert_true(!is_file($dirs['target'] . '/bobs.png'), 'its logo file removed');
    $export = wallos_export_user_data($db, 2, $dirs['target']);
    $source = wallos_export_user_data($db, 1, $dirs['source']);
    foreach (['currencies', 'categories', 'payment_methods', 'household', 'folders'] as $list) {
        assert_same(array_column($source[$list], 'name'), array_column($export[$list], 'name'), "$list are the file's");
    }
    assert_same($keptCategory, $db->querySingle('SELECT MIN(id) FROM categories WHERE user_id = 2'), 'No category keeps its row');
    assert_same($keptMember, $db->querySingle('SELECT MIN(id) FROM household WHERE user_id = 2'), 'so does the first member');

    $copy = $db->querySingle("SELECT * FROM subscriptions WHERE user_id = 2 AND name LIKE 'Netflix%'", true);
    assert_same('Netflix &quot;HD&quot;', $copy['name'], 'escaped again on the way in');
    assert_same('**bold** <x>', $copy['notes'], 'markdown notes kept raw');
    assert_same('https://example.com/?a=1&amp;b=2', $copy['url'], 'url round-trips');
    assert_same('2027-01-31', $copy['anchor_date'], 'anchor kept');
    assert_same(2, $db->querySingle('SELECT user_id FROM currencies WHERE id = ' . (int) $copy['currency_id']), 'currency remapped');
    foreach (['categories' => 'category_id', 'household' => 'payer_user_id', 'folders' => 'folder_id', 'payment_methods' => 'payment_method_id'] as $table => $column) {
        assert_same(2, $db->querySingle("SELECT user_id FROM $table WHERE id = " . (int) $copy[$column]), "$column points at the target's row");
    }
    assert_same(1, $db->querySingle("SELECT COUNT(*) FROM subscription_payers WHERE subscription_id = {$copy['id']}"), 'payer link');
    assert_same(1, $db->querySingle("SELECT COUNT(*) FROM subscription_categories WHERE subscription_id = {$copy['id']}"), 'category link');
    assert_same($copy['id'], $db->querySingle("SELECT replacement_subscription_id FROM subscriptions WHERE user_id = 2 AND name = 'Old'"), 'replacement remapped');
    assert_true($copy['logo'] !== 'netflix.png' && is_file($dirs['target'] . '/' . $copy['logo']), 'logo written under a new name');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE user_id = 1'), 'source untouched');

    wallos_import_user_data($db, 2, $json, $dirs['target']);
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE user_id = 2'), 'not doubled');
    assert_same(1, count(glob($dirs['target'] . '/*.png')), 'the previous copy of the logo is removed');
});

wallos_test('notification day lists survive JSON export and import', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $db->exec("UPDATE subscriptions SET notify_days_before = '[0,3,7]' WHERE id = 500");
    $data = wallos_export_user_data($db, 1, $dirs['source']);
    assert_same([0, 3, 7], $data['subscriptions'][0]['notify_days_list'] ?? null, 'export is an array');
    assert_true(array_key_exists('notify_days_list', $data['subscriptions'][1]), 'legacy row exports the field');
    assert_same(null, $data['subscriptions'][1]['notify_days_list'], 'legacy row exports null');

    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    $row = $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE user_id = 2 AND name LIKE 'Netflix%'", true);
    assert_same('[0,3,7]', $row['notify_days_before'], 'canonical storage');
    $copy = wallos_export_user_data($db, 2, $dirs['target']);
    assert_same([0, 3, 7], $copy['subscriptions'][0]['notify_days_list'], 'list round-trips');

    $data['subscriptions'][0]['notify_days_list'] = [7, 0, 3];
    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    assert_same('[0,3,7]', $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE user_id = 2 AND name LIKE 'Netflix%'"), 'list normalized');
});

wallos_test('notification imports preserve legacy scalars and normalize single day lists', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $base = wallos_export_user_data($db, 1, $dirs['source']);
    foreach ([null, -1, 0, 7, 365] as $days) {
        foreach (['missing', 'null'] as $field) {
            $data = $base;
            $data['subscriptions'][0]['notify_days_before'] = $days;
            unset($data['subscriptions'][0]['notify_days_list']);
            if ($field === 'null') {
                $data['subscriptions'][0]['notify_days_list'] = null;
            }
            wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
            $row = $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE user_id = 2 AND name LIKE 'Netflix%'", true);
            assert_same(json_encode([$days ?? -1]), $row['notify_days_before'], "legacy scalar preserved: $field");
        }
    }
    foreach ([-1, 0, 7, 180] as $day) {
        $data = $base;
        $data['subscriptions'][0]['notify_days_list'] = [$day];
        wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
        $row = $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE user_id = 2 AND name LIKE 'Netflix%'", true);
        assert_same(json_encode([$day]), $row['notify_days_before'], 'single list stored as JSON');
    }
});

wallos_test('invalid notification lists roll back account replacement and written images', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $db->exec("UPDATE subscriptions SET notify_days_before = '[0,3,7]' WHERE id = 500");
    $good = wallos_export_user_data($db, 1, $dirs['source']);
    wallos_import_user_data($db, 2, json_encode($good), $dirs['target']);
    $before = wallos_export_user_data($db, 2, $dirs['target']);
    $files = glob($dirs['target'] . '/*');
    foreach (['[0,3,7]', '', false, 0, [], [0, 0], [-1, 3], [-2], [181], ['3'], [3.5], [null], (object) ['day' => 3], (object) [0, 3]] as $invalid) {
        $data = $good;
        // Invalid array contents fail after the first subscription and image are inserted.
        $data['subscriptions'][1]['notify_days_list'] = $invalid;
        try {
            wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
            assert_true(false, 'invalid notification list accepted');
        } catch (WallosImportException $error) {
            assert_contains('notify_days_list', $error->getMessage(), 'field identified');
        }
        // Compare the full serialized export: the images map is a new object on each read.
        assert_same(json_encode($before, JSON_THROW_ON_ERROR), json_encode(wallos_export_user_data($db, 2, $dirs['target']), JSON_THROW_ON_ERROR), 'account fully restored');
        assert_same($files, glob($dirs['target'] . '/*'), 'new images removed and old image preserved');
    }
});

wallos_test('an import takes the file\'s main currency and its rates', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $data = ['format' => 'wallos-user-data', 'version' => 1, 'main_currency' => 2, 'currencies' => [
        ['id' => 1, 'name' => 'Euro', 'symbol' => 'E', 'code' => 'EUR', 'rate' => 0.5],
        ['id' => 2, 'name' => 'Test', 'symbol' => 'T', 'code' => 'TST', 'rate' => 1],
    ]];
    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    $main = $db->querySingle('SELECT c.code FROM user u JOIN currencies c ON c.id = u.main_currency WHERE u.id = 2');
    assert_same('TST', $main, 'main currency follows');
    assert_equals(0.5, (float) $db->querySingle("SELECT rate FROM currencies WHERE user_id = 2 AND code = 'EUR'"), 'rate kept');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM currencies WHERE user_id = 2'), 'no others left');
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
        'no main currency' => function (&$d) { unset($d['main_currency']); },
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
    $data = ['format' => 'wallos-user-data', 'version' => 1, 'main_currency' => 1,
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

wallos_test('budgets and recorded costs are replaced too', function () {
    [$db, $dirs] = wallos_transfer_fixture();
    $usd = wallos_test_currency_id(1, 1);
    $db->exec("UPDATE user SET budget = 100, period_budget = 50, budget_period_type = 'weekly', budget_period_anchor_date = '2027-01-04' WHERE id = 1");
    $db->exec("INSERT INTO total_yearly_cost (user_id, date, cost, currency) VALUES (1, '2027-01-04', 150, $usd), (1, '2027-01-11', 180, $usd)");
    $db->exec("UPDATE user SET budget = 7 WHERE id = 2");
    $db->exec("INSERT INTO total_yearly_cost (user_id, date, cost, currency) VALUES (2, '2026-12-28', 1, " . wallos_test_currency_id(2, 1) . ")");
    $data = wallos_export_user_data($db, 1, $dirs['source']);

    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    $row = $db->querySingle('SELECT budget, period_budget, budget_period_type, budget_period_anchor_date FROM user WHERE id = 2', true);
    assert_equals(100.0, (float) $row['budget'], 'monthly budget');
    assert_equals(50.0, (float) $row['period_budget'], 'period budget');
    assert_same(['weekly', '2027-01-04'], [$row['budget_period_type'], $row['budget_period_anchor_date']], 'period');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM total_yearly_cost WHERE user_id = 2'), 'old records gone');
    assert_same(150.0, (float) $db->querySingle("SELECT cost FROM total_yearly_cost WHERE user_id = 2 AND date = '2027-01-04'"), 'cost');

    unset($data['budget']);
    wallos_import_user_data($db, 2, json_encode($data), $dirs['target']);
    assert_equals(0.0, (float) $db->querySingle('SELECT budget FROM user WHERE id = 2'), 'no budget in the file, none left');
});
