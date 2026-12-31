<?php
/*
  The dashboard lists the next payments as they will be charged. Converting
  them to the main currency is a separate setting on top of "convert prices",
  and it is off until the user turns it on (#1142).
*/

require_once WALLOS_ROOT . '/includes/upcoming_payments.php';

wallos_test('converting dashboard prices is off for existing users', function () {
    $db = wallos_test_open_database();

    assert_same(0, $db->querySingle('SELECT convert_dashboard_prices FROM settings WHERE user_id = 1'),
        'the dashboard stays as it was after the migration');

    $db->exec('UPDATE settings SET convert_dashboard_prices = 1 WHERE user_id = 1');
    require WALLOS_ROOT . '/migrations/000080.php';
    assert_same(1, $db->querySingle('SELECT convert_dashboard_prices FROM settings WHERE user_id = 1'),
        'a second run of the migration keeps the choice of the user');

    $db->close();
});

wallos_test('dashboard prices are converted only when both settings are on', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $eur = wallos_test_currency_id(1, 0);
    $usd = wallos_test_currency_id(1, 1);
    $subscription = ['price' => 11, 'currency_id' => $usd];

    foreach ([['false', 0], ['true', 0], ['false', 1]] as [$convertCurrency, $convertDashboard]) {
        $settings = ['convertCurrency' => $convertCurrency, 'convert_dashboard_prices' => $convertDashboard];
        assert_same(null, get_converted_dashboard_price($subscription, $eur, $settings, $db, 1),
            "the price stays as charged with convertCurrency $convertCurrency and convert_dashboard_prices $convertDashboard");
    }

    $settings = ['convertCurrency' => 'true', 'convert_dashboard_prices' => 1];
    assert_equals(10.0, round(get_converted_dashboard_price($subscription, $eur, $settings, $db, 1), 2),
        '11 USD at 1.1 USD per EUR is 10 EUR');
    assert_same(null, get_converted_dashboard_price(['price' => 11, 'currency_id' => $eur], $eur, $settings, $db, 1),
        'a price that is already in the main currency is left alone');

    $db->close();
});

wallos_test('every price on the dashboard cards follows the setting', function () {
    $source = file_get_contents(WALLOS_ROOT . '/index.php');

    assert_same(3, substr_count($source, '$subscriptionDisplayPrice = formatDashboardPrice('),
        'overdue renewals, upcoming payments and upcoming cancellations');
    assert_not_contains('$subscriptionDisplayPrice = formatPrice(', $source, 'and no card formats its price around it');
});

wallos_test('a converted card shows the main currency, and the original below it on request', function () {
    require_once WALLOS_ROOT . '/includes/currency_formatter.php';
    $source = file_get_contents(WALLOS_ROOT . '/index.php');
    $start = strpos($source, 'function formatPrice(');
    eval(substr($source, $start, strpos($source, 'function formatDate(') - $start));

    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $eur = wallos_test_currency_id(1, 0);
    $usd = wallos_test_currency_id(1, 1);
    $currencies = [$eur => ['code' => 'EUR', 'symbol' => '€'], $usd => ['code' => 'USD', 'symbol' => '$']];
    $subscription = ['price' => 11, 'currency_id' => $usd];
    $settings = ['convertCurrency' => 'true', 'convert_dashboard_prices' => 1, 'showOriginalPrice' => 'false'];

    assert_same('€10.00', formatDashboardPrice($subscription, $eur, $settings, $currencies, $db, 1), 'the converted price alone');
    $settings['showOriginalPrice'] = 'true';
    assert_same('€10.00 <span class="original_price">($11.00)</span>',
        formatDashboardPrice($subscription, $eur, $settings, $currencies, $db, 1), 'with the original price below it');
    $settings['convert_dashboard_prices'] = 0;
    assert_same('$11.00', formatDashboardPrice($subscription, $eur, $settings, $currencies, $db, 1), 'the price as it will be charged');

    $db->close();
});

wallos_test('a price with no exchange rate keeps its own currency', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $eur = wallos_test_currency_id(1, 0);
    $usd = wallos_test_currency_id(1, 1);
    $db->exec('DELETE FROM fixer');
    $db->exec('UPDATE currencies SET rate = 1 WHERE user_id = 1');
    $settings = ['convertCurrency' => 'true', 'convert_dashboard_prices' => 1];

    assert_same(null, get_converted_dashboard_price(['price' => 11, 'currency_id' => $usd], $eur, $settings, $db, 1),
        'the placeholder rate of a new currency is not used');
    foreach (['subscriptions.php', 'endpoints/subscriptions/get.php'] as $file) {
        assert_contains('&& hasExchangeRate($currencyId, $db, $userId)) {', file_get_contents(WALLOS_ROOT . '/' . $file),
            "the subscriptions list in $file follows the same rule");
    }

    $db->close();
});
