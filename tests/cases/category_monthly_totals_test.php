<?php

wallos_test('category headings show monthly shares in the main currency (#1307)', function () {
    // The list include reads the user's main currency and defines pricing helpers
    // that other tests stub. Load it in its own process with a test database.
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 2, 'alice');
    $db->close();

    $script = <<<'PHP'
chdir($argv[1]);
require 'tests/bootstrap.php';
$db = new SQLite3($argv[2]);
$userId = 2;
require 'includes/list_subscriptions.php';

// Keep the currency output independent of the locale and ext-intl.
class CurrencyFormatter
{
    public static function format($amount, $code)
    {
        return $code . number_format($amount, 2, '.', '');
    }
}
$usd = wallos_test_currency_id($userId, 1);
$currencies = [$mainCurrencyId => ['code' => 'EUR', 'symbol' => '&euro;']];
$categories = [7 => ['name' => 'TV &amp; Film'], 8 => ['name' => 'Music'], 9 => ['name' => 'Paused']];
$i18n = ['per_month' => 'mois', 'lifetime_purchases' => 'Lifetime'];
$annual = ['price' => 132, 'currency_id' => $usd, 'cycle' => 4, 'frequency' => 1, 'inactive' => 0, 'user_id' => $userId];
$quarterly = ['price' => 30, 'currency_id' => $mainCurrencyId, 'cycle' => 3, 'frequency' => 3, 'inactive' => 0, 'user_id' => $userId];
addCategoryMonthlyCost($categories, $annual, [7, 8], $mainCurrencyId, $db);
addCategoryMonthlyCost($categories, $quarterly, [7], $mainCurrencyId, $db);
addCategoryMonthlyCost($categories, ['inactive' => 1] + $annual, [9], $mainCurrencyId, $db);
addCategoryMonthlyCost($categories, ['cycle' => 5] + $annual, [7], $mainCurrencyId, $db);

$rows = [
    ['category_id' => 7, 'one_time' => false],
    ['category_id' => 7, 'one_time' => false],
    ['category_id' => 8, 'one_time' => false],
    ['category_id' => 9, 'one_time' => false],
    ['category_id' => 7, 'one_time' => true],
];
$items = prepareSubscriptionsForDisplay($rows, 'category_id', $categories, [], $i18n, 'false', $currencies, $mainCurrencyId);
echo json_encode(array_map(fn($item) => array_map('htmlToText', $item['headings']), $items));
PHP;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file), $output, $status);
    assert_same(0, $status, 'list helper ran');
    $headings = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
    // USD 132/year at 1.1 USD/EUR adds EUR 5/month to each category.
    assert_same(['TV & Film · €15.00 / mois'], $headings[0], 'category name and quarterly cost');
    assert_same([], $headings[1], 'same group has only one heading');
    assert_same(['Music · €5.00 / mois'], $headings[2], 'the secondary category gets its share');
    assert_same(['Paused · €0.00 / mois'], $headings[3], 'inactive costs are excluded');
    assert_same(['Lifetime', 'TV & Film'], $headings[4], 'no monthly label for lifetime purchases');
});

wallos_test('a category total is left out when different currencies cannot be converted', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 2, 'alice');
    $db->exec('DELETE FROM fixer');
    // Without a provider a currency keeps the 1 it was created with.
    $db->exec('UPDATE currencies SET rate = 1 WHERE user_id = 2');
    $db->close();

    $script = <<<'PHP'
chdir($argv[1]);
require 'tests/bootstrap.php';
$db = new SQLite3($argv[2]);
$userId = 2;
require 'includes/list_subscriptions.php';

$main = $mainCurrencyId;
$usd = wallos_test_currency_id($userId, 1);
$categories = [7 => [], 8 => [], 9 => []];
$monthly = ['price' => 10, 'cycle' => 3, 'frequency' => 1, 'inactive' => 0, 'user_id' => $userId];
addCategoryMonthlyCost($categories, ['currency_id' => $main] + $monthly, [7], $main, $db);
addCategoryMonthlyCost($categories, ['currency_id' => $usd] + $monthly, [7, 8], $main, $db);
addCategoryMonthlyCost($categories, ['currency_id' => $main] + $monthly, [9], $main, $db);
$totals = fn() => array_map(fn($category) => categoryMonthlyTotal($category, $main), $categories);
$result = ['without' => $totals(), 'main' => $main, 'usd' => $usd];

// With a provider saved, a rate of 1 is a real rate.
$db->exec("INSERT INTO fixer (api_key, user_id, provider) VALUES ('', $userId, 2)");
$categories = [7 => []];
addCategoryMonthlyCost($categories, ['currency_id' => $main] + $monthly, [7], $main, $db);
addCategoryMonthlyCost($categories, ['currency_id' => $usd] + $monthly, [7], $main, $db);
$result['with'] = categoryMonthlyTotal($categories[7], $main);
echo json_encode($result);
PHP;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file), $output, $status);
    assert_same(0, $status, 'list helpers ran');
    $result = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);

    assert_same(null, $result['without'][7], 'mixed currencies without a rate show no total');
    assert_equals([5, $result['usd']], $result['without'][8], 'one foreign currency is totalled in itself');
    assert_equals([10, $result['main']], $result['without'][9], 'the main currency needs no rate');
    assert_equals([20, $result['main']], $result['with'], 'with a provider both are converted');
});

wallos_test('a folder card has no total when its currencies cannot be converted', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 2, 'alice');
    $db->exec('DELETE FROM fixer');
    $db->exec('UPDATE currencies SET rate = 1 WHERE user_id = 2');
    $db->close();

    $script = <<<'PHP'
chdir($argv[1]);
require 'tests/bootstrap.php';
$db = new SQLite3($argv[2]);
$userId = 2;
require 'includes/list_subscriptions.php';

$main = $mainCurrencyId;
$usd = wallos_test_currency_id($userId, 1);
foreach ([[1, $main], [1, $usd], [2, $usd], [3, $main]] as [$folder, $currency]) {
    $db->exec("INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, folder_id)
               VALUES ($userId, 'x', 10, $currency, '2027-01-01', 3, 1, 0, $folder)");
}
$stats = calculateFolderStats($db, $userId, [1 => [], 2 => [], 3 => [], 4 => []], $main);
echo json_encode(['totals' => array_map(fn($stat) => categoryMonthlyTotal($stat, $main), $stats), 'main' => $main, 'usd' => $usd]);
PHP;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file), $output, $status);
    assert_same(0, $status, 'folder helpers ran');
    $result = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);

    assert_same(null, $result['totals'][1], 'mixed currencies');
    assert_equals([10, $result['usd']], $result['totals'][2], 'one foreign currency');
    assert_equals([10, $result['main']], $result['totals'][3], 'main currency');
    assert_equals([0, $result['main']], $result['totals'][4], 'empty folder');
});
