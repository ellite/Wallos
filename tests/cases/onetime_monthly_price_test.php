<?php
/*
  With "Calculate and show monthly price for all subscriptions" enabled,
  one-time purchases (cycle 5) have no recurring monthly equivalent and must
  keep their actual price on the subscription list instead of showing 0.00,
  while monthly totals (getPricePerMonth / folder monthly totals) continue to
  count them as 0 (#1371).

  Helpers are evaluated in their own namespace so they always exercise the
  real implementations from includes/list_subscriptions.php even when another
  test case defines a global getPricePerMonth() stub.
*/

require_once WALLOS_ROOT . '/includes/currency_rates.php';

function onetime_monthly_price_load_helpers()
{
    if (function_exists('WallosTest\\OnetimeMonthlyPrice\\getDisplayPrice')) {
        return;
    }

    $source = file_get_contents(WALLOS_ROOT . '/includes/list_subscriptions.php');
    $code = "namespace WallosTest\\OnetimeMonthlyPrice;\n";
    $names = [
        'getPricePerMonth',
        'getPriceConverted',
        'getDisplayPrice',
        'getSortPrice',
        'sortSubscriptionsByPrice',
        'calculateFolderStats',
        'addCategoryMonthlyCost',
        'hasExchangeRate',
    ];
    foreach ($names as $name) {
        $start = strpos($source, 'function ' . $name . '(');
        assert_true($start !== false, $name . ' found in includes/list_subscriptions.php');
        $end = strpos($source, "\n}", $start);
        assert_true($end !== false, $name . ' closing brace found');
        $code .= substr($source, $start, $end - $start + 2) . "\n";
    }
    eval($code);
}

wallos_test('one-time purchases keep their real price when showMonthlyPrice is enabled (#1371)', function () {
    onetime_monthly_price_load_helpers();

    $monthlyOn = ['showMonthlyPrice' => 'true'];
    $monthlyOff = ['showMonthlyPrice' => 'false'];

    assert_same(49.0, \WallosTest\OnetimeMonthlyPrice\getDisplayPrice(49.0, 5, 1, $monthlyOn),
        'one-time int cycle keeps its real price when monthly price is on');
    assert_same(49.0, \WallosTest\OnetimeMonthlyPrice\getDisplayPrice(49.0, '5', '1', $monthlyOn),
        'one-time string cycle keeps its real price when monthly price is on');
    assert_same(49.0, \WallosTest\OnetimeMonthlyPrice\getDisplayPrice(49.0, 5, 1, $monthlyOff),
        'one-time keeps its real price when monthly price is off');

    assert_same(10.0, \WallosTest\OnetimeMonthlyPrice\getDisplayPrice(120.0, 4, 1, $monthlyOn),
        'yearly subscription still converts to monthly price');
    assert_same(120.0, \WallosTest\OnetimeMonthlyPrice\getDisplayPrice(120.0, 4, 1, $monthlyOff),
        'yearly subscription keeps cycle price when monthly price is off');
    assert_same(5.0, \WallosTest\OnetimeMonthlyPrice\getDisplayPrice(10.0, 3, 2, $monthlyOn),
        'bi-monthly subscription still converts to monthly price');
});

wallos_test('monthly totals still exclude one-time purchases', function () {
    onetime_monthly_price_load_helpers();

    assert_same(0, \WallosTest\OnetimeMonthlyPrice\getPricePerMonth(5, 1, 49.0),
        'getPricePerMonth still returns 0 for one-time purchases');

    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $currencyId = wallos_test_currency_id(1, 0);

    $db->exec("INSERT INTO folders (id, name, color, user_id) VALUES (1, 'Tools', '#336699', 1)");

    $stmt = $db->prepare('INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, folder_id)
                          VALUES (1, :name, :price, :currencyId, :nextPayment, :cycle, 1, 0, 1)');
    foreach ([['Lifetime Editor', 49.0, 5], ['Yearly Tool', 120.0, 4]] as [$name, $price, $cycle]) {
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':price', $price, SQLITE3_FLOAT);
        $stmt->bindValue(':currencyId', $currencyId, SQLITE3_INTEGER);
        $stmt->bindValue(':nextPayment', '2027-01-01', SQLITE3_TEXT);
        $stmt->bindValue(':cycle', $cycle, SQLITE3_INTEGER);
        $stmt->execute();
    }

    $stats = \WallosTest\OnetimeMonthlyPrice\calculateFolderStats(
        $db,
        1,
        [1 => ['id' => 1, 'name' => 'Tools', 'color' => '#336699']],
        $currencyId
    );
    assert_same(2, $stats[1]['count'], 'folder count includes both subscriptions');
    assert_equals(10.0, $stats[1]['monthly_total'], 'folder monthly total excludes the one-time purchase');

    $db->close();
});

wallos_test('price sorting ranks one-time purchases by their displayed price when showMonthlyPrice is on', function () {
    onetime_monthly_price_load_helpers();

    $monthlyOn = ['showMonthlyPrice' => 'true'];
    assert_same(49.0, \WallosTest\OnetimeMonthlyPrice\getSortPrice('49', 1, 1, 5, 1, $monthlyOn, null),
        'one-time sort price keeps real price');
    assert_same(10.0, \WallosTest\OnetimeMonthlyPrice\getSortPrice('120', 1, 1, 4, 1, $monthlyOn, null),
        'yearly sort price still uses monthly price');

    $items = [
        ['id' => 1, 'inactive' => 0, 'sort_price' => \WallosTest\OnetimeMonthlyPrice\getSortPrice('15', 1, 1, 5, 1, $monthlyOn, null)],
        ['id' => 2, 'inactive' => 0, 'sort_price' => \WallosTest\OnetimeMonthlyPrice\getSortPrice('49', 1, 1, 5, 1, $monthlyOn, null)],
    ];
    \WallosTest\OnetimeMonthlyPrice\sortSubscriptionsByPrice($items, false);
    assert_same([2, 1], array_column($items, 'id'), 'more expensive one-time purchase ranks first');
});

wallos_test('both the subscription list page and JSON endpoint use getDisplayPrice', function () {
    foreach (['subscriptions.php', 'endpoints/subscriptions/get.php'] as $file) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        assert_contains('getDisplayPrice($print[$id][\'price\'], $cycle, $frequency, $settings)', $source,
            $file . ' computes row display price via getDisplayPrice');
        assert_not_contains('getPricePerMonth($cycle, $frequency, $print[$id][\'price\'])', $source,
            $file . ' no longer applies getPricePerMonth directly to row prices');
    }
});
