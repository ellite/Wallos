<?php
/*
  Free trials (#34). trial_end_date is the first day that is paid for: nothing
  is counted before it, the normal price from it on. Amounts are worked out by
  hand next to each assertion; the dated ones use fixed dates, and the pages that
  ask for "today" get dates relative to it.
*/
require_once WALLOS_ROOT . '/includes/payment_schedule.php';
require_once WALLOS_ROOT . '/includes/budget_period_calculations.php';
require_once __DIR__ . '/api_bridge_test.php';
require_once __DIR__ . '/api_folders_actions_test.php';

function free_trial_day($offset)
{
    return (new DateTime('today'))->modify("$offset days")->format('Y-m-d');
}

/** Adds a subscription of user 1; anything not given is a plain monthly one. */
function free_trial_insert($db, array $fields)
{
    $fields += ['user_id' => 1, 'name' => 'Service', 'price' => 10, 'currency_id' => wallos_test_currency_id(1, 0),
        'next_payment' => free_trial_day(1), 'cycle' => 3, 'frequency' => 1, 'inactive' => 0, 'auto_renew' => 1,
        'notify' => 1, 'notify_days_before' => 1, 'category_id' => 1, 'payer_user_id' => 1, 'payment_method_id' => 1, 'trial_end_date' => null];
    $stmt = $db->prepare('INSERT INTO subscriptions (' . implode(', ', array_keys($fields)) . ')
        VALUES (:' . implode(', :', array_keys($fields)) . ')');
    foreach ($fields as $name => $value) {
        $stmt->bindValue(":$name", $value);
    }
    $stmt->execute();

    return $db->lastInsertRowID();
}

/** The numbers of the statistics page, which can be computed once per process. */
function free_trial_stats($file)
{
    $script = <<<'CODE'
$db = new SQLite3($argv[1]);
$userId = 1;
$userData = $db->querySingle('SELECT * FROM user WHERE id = 1', true);
$lang = 'en';
$i18n = [];
function translate($text, $translations) { return $text; }
require $argv[2] . '/includes/stats_calculations.php';
require $argv[2] . '/includes/stats_extra_calculations.php';
echo json_encode(array_map(fn($value) => is_numeric($value) ? round($value, 2) : $value, [
    'monthly' => $totalCostPerMonth,
    'yearly' => $totalCostPerYear,
    'average' => $averageSubscriptionCost,
    'most_expensive' => $mostExpensiveSubscription['price'],
    'cheapest' => $cheapestSubscription['price'] ?? null,
    'savings' => $totalSavingsPerMonth,
    'active' => $activeSubscriptions,
    'trials' => $trialSubscriptions,
    'due_this_month' => $amountDueThisMonth,
    'needed_this_period' => $amountNeededThisPeriod,
    'lifetime' => $totalLifetimeSpend,
    'by_currency' => array_sum($currencySpend),
    'by_cycle' => array_sum($cycleSpend),
    'in_histogram' => count($activeMonthlyPrices),
    'projection' => array_sum(array_column($projectionDataPoints, 'y')),
]));
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(WALLOS_ROOT) . ' 2>/dev/null');

    return json_decode((string) $output, true) ?? ['error' => $output];
}

/** Calls an endpoint of the web pages as user 1. */
function free_trial_web($file, $endpoint, array $post = [], array $get = [])
{
    $script = <<<'CODE'
chdir($argv[1] . '/endpoints/' . dirname($argv[3]));
$db = new SQLite3($argv[2]);
$userId = 1;
require '../../includes/i18n/languages.php';
require '../../includes/i18n/getlang.php';
require '../../includes/i18n/en.php';
session_save_path(sys_get_temp_dir());
require '../../libs/csrf.php';
$_SESSION = ['loggedin' => true, 'userId' => 1, 'username' => 'alice', 'csrf_token' => 'test-csrf'];
[$_POST, $_GET] = json_decode($argv[4], true);
$_POST['csrf_token'] = 'test-csrf';
$_SERVER['REQUEST_METHOD'] = $_GET ? 'GET' : 'POST';
$source = file_get_contents(basename($argv[3]));
eval('?>' . str_replace("require_once '../../includes/connect_endpoint.php';", '', $source));
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($endpoint)
        . ' ' . escapeshellarg(json_encode([$post, $get])) . ' 2>/dev/null');

    return json_decode((string) $output, true) ?? $output;
}

/** Total of get_monthly_cost.php for a month, from its own loop. */
function free_trial_monthly_cost(array $subscriptions, $year, $month)
{
    $source = file_get_contents(WALLOS_ROOT . '/api/subscriptions/get_monthly_cost.php');
    $start = strpos($source, '    foreach ($subscriptions as $subscription) {');
    $userCurrencyId = wallos_test_currency_id(1, 0);
    $canConvertCurrency = true;
    $currencies = [$userCurrencyId => 1.0, wallos_test_currency_id(1, 1) => 1.1];
    $monthlyCost = 0;
    eval(substr($source, $start, strpos($source, '    $formatter =', $start) - $start));

    return round($monthlyCost, 2);
}

wallos_test('a trial is free before its end date and not on it, whatever the date it is asked about', function () {
    $trial = ['trial_end_date' => '2028-03-01'];
    assert_same(true, wallos_in_trial($trial, '2028-02-28'), 'two days before, in a leap year');
    assert_same(true, wallos_in_trial($trial, '2028-02-29'), 'the last free day');
    assert_same(false, wallos_in_trial($trial, '2028-03-01'), 'the end date is paid for');
    assert_same(false, wallos_in_trial($trial, '2028-03-02'), 'and so is every day after');
    foreach ([[], ['trial_end_date' => null], ['trial_end_date' => ''], ['trial_end_date' => '2028-02-30'], ['trial_end_date' => 'soon']] as $none) {
        assert_same(false, wallos_in_trial($none, '2000-01-01'), 'no trial: ' . json_encode($none));
    }

    $timezone = date_default_timezone_get();
    try {
        // 25 hours apart, so it is never the same day in both.
        date_default_timezone_set('Pacific/Kiritimati');
        $ending = ['trial_end_date' => date('Y-m-d')];
        assert_same(false, wallos_in_trial($ending), 'over where that day has begun');
        date_default_timezone_set('Pacific/Pago_Pago');
        assert_same(true, wallos_in_trial($ending), 'still free where it has not');
    } finally {
        date_default_timezone_set($timezone);
    }
});

wallos_test('the first payment cannot come before the trial ends', function () {
    assert_same(true, wallos_valid_trial_end('2027-01-15', '2027-01-15'), 'the day it ends');
    assert_same(true, wallos_valid_trial_end('2027-01-15', '2027-02-01'), 'or later');
    assert_same(true, wallos_valid_trial_end('2020-01-15', '2027-02-01'), 'a trial that is long over');
    assert_same(false, wallos_valid_trial_end('2027-01-16', '2027-01-15'), 'not before');
    assert_same(false, wallos_valid_trial_end('2027-02-30', '2027-03-15'), 'not a date');
    assert_same(false, wallos_valid_trial_end(['2027-01-01'], '2027-03-15'), 'not a string');
});

wallos_test('the dated totals agree: calendar, budget period and monthly cost API', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    // Weekly, 11 USD = 10 EUR, free until Wed 13 January 2027: 13, 20 and 27 January, then 3, 10, 17 and 24 February.
    $weekly = free_trial_insert($db, ['name' => 'Weekly', 'price' => 11, 'currency_id' => wallos_test_currency_id(1, 1),
        'cycle' => 2, 'next_payment' => '2027-01-13', 'trial_end_date' => '2027-01-13']);
    // Monthly, 7 EUR, ending on 31 January: one payment then, none before, and one on 28 February.
    free_trial_insert($db, ['name' => 'Month end', 'price' => 7, 'next_payment' => '2027-01-31', 'trial_end_date' => '2027-01-31', 'anchor_date' => '2027-01-31']);
    // Monthly, 5 EUR, no trial: one payment a month in every month.
    free_trial_insert($db, ['name' => 'Control', 'price' => 5, 'next_payment' => '2027-01-20']);

    $rows = [];
    $result = $db->query('SELECT * FROM subscriptions');
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $rows[$row['id']] = $row;
    }
    $days = fn($from, $to) => array_map(fn($day) => $day->format('Y-m-d'),
        getSubscriptionOccurrencesInRange($rows[$weekly], new DateTime($from), new DateTime($to)));
    assert_same([], $days('2026-12-01', '2027-01-12'), 'nothing up to the day before');
    assert_same(['2027-01-13', '2027-01-20', '2027-01-27'], $days('2027-01-01', '2027-01-31'), 'a trial ending inside the month');
    assert_same(['2027-02-03', '2027-02-10', '2027-02-17', '2027-02-24'], $days('2027-02-01', '2027-02-28'), 'every payment after it');

    // After some renewals the schedule is walked back from a later payment.
    $rows[$weekly]['next_payment'] = '2027-02-24';
    assert_same(['2027-01-13', '2027-01-20', '2027-01-27'], $days('2027-01-01', '2027-01-31'), 'looking back stops at the trial end');
    $rows[$weekly]['next_payment'] = '2027-01-13';

    // December: 5. January: 3 x 10 + 7 + 5 = 42. February: 4 x 10 + 7 + 5 = 52.
    foreach ([['2026-12-01', '2026-12-31', 5.0], ['2027-01-01', '2027-01-31', 42.0], ['2027-02-01', '2027-02-28', 52.0]] as [$from, $to, $expected]) {
        $calendar = 0;
        foreach ($rows as $row) {
            $calendar += count(getSubscriptionOccurrencesInRange($row, new DateTime($from), new DateTime($to)))
                * wallos_convert_price($row['price'], $row['currency_id'], $db, 1);
        }
        $period = computeAmountNeededInPeriod(array_values($rows), new DateTime($from), new DateTime($to), $db, 1, false);
        assert_equals($expected, round($calendar, 2), "calendar, $from");
        assert_equals($expected, round(is_array($period) ? $period['amount'] : $period, 2), "period, $from");
        assert_equals($expected, free_trial_monthly_cost(array_values($rows), (int) substr($from, 0, 4), (int) substr($from, 5, 2)), "monthly cost, $from");
    }
});

wallos_test('the statistics leave a trial out until the day it ends', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    // Free for now: 22 USD = 20 EUR a month. Inactive and free: it saves nothing yet.
    $trial = free_trial_insert($db, ['name' => 'Trial', 'price' => 22, 'currency_id' => wallos_test_currency_id(1, 1),
        'start_date' => free_trial_day(-10), 'next_payment' => free_trial_day(1), 'trial_end_date' => free_trial_day(1)]);
    $stopped = free_trial_insert($db, ['name' => 'Stopped in trial', 'price' => 50, 'inactive' => 1, 'next_payment' => free_trial_day(1), 'trial_end_date' => free_trial_day(1)]);
    // 30 a month, 100 days old, of which the last 40 were paid for.
    free_trial_insert($db, ['name' => 'Converted', 'price' => 30, 'start_date' => free_trial_day(-100),
        'next_payment' => free_trial_day(0), 'trial_end_date' => free_trial_day(-40)]);
    // 120 a year is 10 a month; 4 a month is saved.
    free_trial_insert($db, ['name' => 'Yearly', 'price' => 120, 'cycle' => 4, 'next_payment' => free_trial_day(0)]);
    free_trial_insert($db, ['name' => 'Stopped', 'price' => 4, 'inactive' => 1]);

    // What falls due tomorrow is due this month unless tomorrow is the 1st.
    $tomorrow = free_trial_day(1) <= date('Y-m-t') ? 20.0 : 0.0;
    $before = free_trial_stats($file);
    assert_equals(40, $before['monthly'] ?? $before, 'monthly: 30 + 10');
    assert_equals(480, $before['yearly'], 'yearly: 40 x 12');
    assert_equals(20, $before['average'], 'average of the two that cost something');
    assert_equals(30, $before['most_expensive'], 'most expensive');
    assert_equals(10, $before['cheapest'], 'cheapest is not the trial');
    assert_equals(4, $before['savings'], 'savings');
    assert_equals(3, $before['active'], 'a trial is an active subscription');
    assert_equals(1, $before['trials'], 'and counted as a trial');
    assert_equals(150 + $tomorrow, $before['due_this_month'], 'due this month: 30 + 120, and the first payment');
    assert_equals(40, $before['by_currency'], 'the split by currency adds up to the total');
    assert_equals(40, $before['by_cycle'], 'and the one by cycle');
    assert_equals(2, $before['in_histogram'], 'the price histogram has no price for the trial');
    assert_equals(39.42, $before['lifetime'], 'lifetime: 30 x 40 / 30.44');

    // The same data a day later, as far as the two trials are concerned.
    $db->exec("UPDATE subscriptions SET trial_end_date = '" . free_trial_day(0) . "' WHERE id IN ($trial, $stopped)");
    $after = free_trial_stats($file);
    assert_equals(60, $after['monthly'] ?? $after, 'monthly: 20 + 30 + 10');
    assert_equals(720, $after['yearly'], 'yearly');
    assert_equals(20, $after['average'], 'average of all three');
    assert_equals(54, $after['savings'], 'savings: 50 + 4');
    assert_equals(0, $after['trials'], 'no trials left');
    assert_equals(60, $after['by_currency'], 'split by currency');
    assert_equals(60, $after['by_cycle'], 'split by cycle');
    assert_equals(3, $after['in_histogram'], 'all three prices');
    assert_equals($before['projection'], $after['projection'], 'the payments ahead are the same');

    // Nothing but trials.
    $db->exec("DELETE FROM subscriptions WHERE id != $trial");
    $db->exec("UPDATE subscriptions SET trial_end_date = '" . free_trial_day(1) . "'");
    $only = free_trial_stats($file);
    assert_equals(0, $only['monthly'] ?? $only, 'nothing is paid');
    assert_equals(0, $only['average'], 'and there is no average to take');
    assert_same(null, $only['cheapest'], 'nor a cheapest');

    // A trial replacing a stopped subscription takes nothing off its savings yet.
    $db->exec("UPDATE subscriptions SET inactive = 0 WHERE id = $trial");
    free_trial_insert($db, ['name' => 'Replaced', 'price' => 9, 'inactive' => 1, 'replacement_subscription_id' => $trial]);
    assert_equals(9, free_trial_stats($file)['savings'], 'all of it is saved during the trial');
    $db->exec("UPDATE subscriptions SET trial_end_date = NULL WHERE id = $trial");
    assert_equals(-11, free_trial_stats($file)['savings'], '9 - 20 after it');
});

wallos_test('a subscription without a trial gives the same statistics as one whose trial is over', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    foreach ([[1, 2], [2, 1], [3, 3], [4, 1], [5, 1]] as [$cycle, $frequency]) {
        free_trial_insert($db, ['price' => 12, 'cycle' => $cycle, 'frequency' => $frequency, 'next_payment' => free_trial_day(3), 'start_date' => free_trial_day(-50)]);
    }
    $none = free_trial_stats($file);
    // 12 x 15 + 12 x 4.35 + 12 / 3 + 12 / 12 = 237.2, the one-time purchase is not monthly.
    assert_equals(237.2, $none['monthly'] ?? $none, 'without a trial');
    $db->exec("UPDATE subscriptions SET trial_end_date = '" . free_trial_day(-50) . "'");
    assert_same($none, free_trial_stats($file), 'with one that ended the day it started');
});

wallos_test('folder totals and what cancelling would save leave a trial out', function () {
    require_once WALLOS_ROOT . '/includes/upcoming_cancellations.php';
    $script = <<<'CODE'
$db = new SQLite3($argv[1]);
$userId = 1;
$i18n = [];
chdir($argv[2]);
$lang = 'en';
$_COOKIE = [];
require 'includes/i18n/languages.php';
require 'includes/i18n/en.php';
set_include_path($argv[2] . '/includes');
require 'includes/list_subscriptions.php';
require 'includes/upcoming_cancellations.php';
echo json_encode([
    calculateFolderStats($db, 1, [500 => []], (int) $argv[3])[500],
    get_upcoming_cancellations_monthly_value(get_upcoming_cancellations($db, 1), $db, 1),
]);
CODE;
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("INSERT INTO folders (id, name, color, \"order\", user_id) VALUES (500, 'Media', '#112233', 1, 1)");
    $shared = ['folder_id' => 500, 'cancellation_date' => free_trial_day(1)];
    $trial = free_trial_insert($db, $shared + ['price' => 20, 'trial_end_date' => free_trial_day(1)]);
    free_trial_insert($db, $shared + ['price' => 3]);

    $read = fn() => json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . wallos_test_currency_id(1, 0) . ' 2>/dev/null'), true);
    [$folder, $cancelling] = $read();
    assert_same(2, $folder['count'] ?? null, 'both are in the folder');
    assert_equals(3, $folder['monthly_total'], 'one costs something');
    assert_equals(3, $cancelling, 'and would be saved');

    $db->exec("UPDATE subscriptions SET trial_end_date = '" . free_trial_day(0) . "' WHERE id = $trial");
    [$folder, $cancelling] = $read();
    assert_equals(23, $folder['monthly_total'], 'both from the day the trial ends');
    assert_equals(23, $cancelling, 'for cancelling too');
});

wallos_test('the recorded yearly cost follows the day in the server\'s time zone', function () {
    $app = wallos_http_app();
    $db = $app['db'];
    $day = (new DateTime('now', new DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');
    $ids = [
        free_trial_insert($db, ['price' => 10, 'next_payment' => $day, 'trial_end_date' => $day]),
        free_trial_insert($db, ['price' => 1]),
    ];
    $run = function ($timezone) use ($app, $db) {
        $db->exec('DELETE FROM total_yearly_cost WHERE user_id = 1');
        shell_exec('cd ' . escapeshellarg($app['root'] . '/endpoints/cronjobs') . " && TZ=$timezone " . escapeshellarg(PHP_BINARY) . ' storetotalyearlycost.php');

        return $db->querySingle('SELECT cost FROM total_yearly_cost WHERE user_id = 1');
    };
    assert_equals(132, $run('Pacific/Kiritimati'), 'the trial is over: (10 + 1) x 12');
    assert_equals(12, $run('Pacific/Pago_Pago'), 'a day behind it is not: 1 x 12');
    $db->exec('DELETE FROM subscriptions WHERE id IN (' . implode(',', $ids) . ')');
});

wallos_test('one reminder before a trial ends, in place of the one for the payment', function () {
    $trial = ['trial_end_date' => '2027-01-15', 'next_payment' => '2027-01-15'];
    assert_same(['2027-01-15', true], wallos_reminder_date($trial, '2027-01-14'), 'before');
    assert_same(['2027-01-15', true], wallos_reminder_date($trial, '2027-01-15'), 'on the day');
    assert_same(['2027-02-15', false], wallos_reminder_date(['next_payment' => '2027-02-15'] + $trial, '2027-01-16'), 'after');
    assert_same(['2027-01-15', false], wallos_reminder_date(['trial_end_date' => null] + $trial, '2027-01-14'), 'no trial');

    // The real job. Its only channel points at this machine, which is refused, so nothing is sent.
    $app = wallos_http_app();
    $db = $app['db'];
    $db->exec("INSERT INTO webhook_notifications (enabled, url, user_id) VALUES (1, 'http://127.0.0.1:9/', 1)");
    $db->exec('INSERT INTO notification_settings (days, user_id) VALUES (1, 1)');
    $free = ['notify_days_before' => 2, 'trial_end_date' => free_trial_day(2), 'next_payment' => free_trial_day(2)];
    $ids = [];
    foreach ([
        'Ends in two days' => $free,
        'Pays after it ends' => ['next_payment' => free_trial_day(9)] + $free,
        'Pays sooner than it would say' => ['trial_end_date' => free_trial_day(5), 'next_payment' => free_trial_day(5)] + $free,
        'Converted' => ['trial_end_date' => free_trial_day(-1), 'next_payment' => free_trial_day(29)] + $free,
        'Converted and renewing' => ['trial_end_date' => free_trial_day(-28)] + $free,
        'Cancelled' => ['inactive' => 1] + $free,
        'Reminders off' => ['notify' => 0] + $free,
        'No trial' => ['trial_end_date' => null] + $free,
    ] as $name => $fields) {
        $ids[] = free_trial_insert($db, ['name' => $name] + $fields);
    }
    $output = (string) shell_exec('cd ' . escapeshellarg($app['root'] . '/endpoints/cronjobs') . ' && TZ=' . escapeshellarg(date_default_timezone_get())
        . ' ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr sendnotifications.php 2>/dev/null');
    preg_match_all('~Subscription: (.*?)<br />Next payment date: (.*?)<br />~', $output, $sent);
    assert_same(['Ends in two days', 'Pays after it ends', 'Converted and renewing', 'No trial'], $sent[1], 'who is reminded, once each');
    assert_same(array_fill(0, 4, free_trial_day(2)), $sent[2], 'and of which day');

    $db->exec('DELETE FROM webhook_notifications WHERE user_id = 1');
    $db->exec('DELETE FROM notification_settings WHERE user_id = 1');
    $db->exec('DELETE FROM subscriptions WHERE id IN (' . implode(',', $ids) . ')');
});

wallos_test('a trial reminder says that it is one', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/cronjobs/sendnotifications.php');
    $start = strpos($source, 'function buildNotificationMessage(');
    $code = substr($source, $start, strpos($source, "\n}\n", $start) + 3 - $start);
    $script = 'require $argv[1] . "/includes/i18n/en.php"; function translate($key, $i18n) { return $i18n[$key]; }'
        . 'function getDaysText($days) { return "In $days days"; }' . $code
        . '$entry = ["name" => "Music", "formatted_price" => "EUR 10", "days" => 2];'
        . 'echo buildNotificationMessage("", [$entry, ["trial_ends" => true] + $entry], "", false);';
    $lines = explode("\n", (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' ' . escapeshellarg(WALLOS_ROOT)));
    assert_same('Music for EUR 10 (In 2 days)', $lines[1] ?? null, 'a payment');
    assert_same('Music: free trial ends, then EUR 10 (In 2 days)', $lines[2] ?? null, 'the end of a trial');
});

wallos_test('the AI recommendations are told that a price is not paid yet', function () {
    $currencies = [1 => ['code' => 'EUR']];
    foreach (['endpoints/ai/generate_recommendations.php', 'endpoints/cronjobs/generaterecommendations.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        $start = strpos($source, '$price = round($row[\'price\'], 2);');
        $fragment = substr($source, $start, strpos($source, '$payerName', $start) - $start);
        $end = free_trial_day(1);
        foreach ([[$end, "10 EUR (free trial until $end)"], [free_trial_day(0), '10 EUR'], [null, '10 EUR']] as [$trialEnd, $expected]) {
            $row = ['price' => 10, 'currency_id' => 1, 'trial_end_date' => $trialEnd];
            eval($fragment);
            assert_same($expected, $priceFormatted, $path);
        }
    }
});

wallos_test('the form saves, shows, keeps and clears a trial', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("INSERT INTO household (id, name, email, user_id) VALUES (500, 'Ana', '', 1)");
    $form = ['name' => 'Service', 'price' => '10', 'currency_id' => wallos_test_currency_id(1, 0), 'frequency' => '1', 'cycle' => '3',
        'next_payment' => '2027-01-15', 'start_date' => '2027-01-01', 'payment_method_id' => '1', 'payer_user_id' => ['500'], 'category_id' => [],
        'notes' => '', 'url' => '', 'logo-url' => '', 'auto_renew' => 'on', 'notify_days_before' => '-1', 'replacement_subscription_id' => '0'];
    $add = fn($fields) => free_trial_web($file, 'subscription/add.php', $fields + $form);
    $stored = fn($id) => $db->querySingle("SELECT trial_end_date FROM subscriptions WHERE id = $id");

    assert_same('Success', $add(['trial_end_date' => '2027-01-15'])['status'] ?? null, 'added');
    $id = $db->querySingle('SELECT MAX(id) FROM subscriptions');
    assert_same('2027-01-15', $stored($id), 'stored');
    assert_equals(10, $db->querySingle("SELECT price FROM subscriptions WHERE id = $id"), 'with its price');
    $shown = free_trial_web($file, 'subscription/get.php', [], ['id' => $id]);
    assert_same('2027-01-15', $shown['trial_end_date'] ?? null, 'given back to the form');

    foreach (['2027-01-16', '2027-02-30', 'soon'] as $bad) {
        assert_same('The trial has to end on or before the next payment date.', $add(['id' => $id, 'trial_end_date' => $bad])['message'] ?? null, "refused: $bad");
    }
    assert_same('2027-01-15', $stored($id), 'a refusal changes nothing');
    assert_same('Success', $add(['id' => $id, 'trial_end_date' => ''])['status'] ?? null, 'saved without one');
    assert_same(null, $stored($id), 'cleared');
    assert_same('Success', $add([])['status'] ?? null, 'a form that knows no trials');
    assert_same(null, $stored($id + 1), 'adds none');
    $add(['cycle' => '5', 'trial_end_date' => '2027-01-15']);
    assert_same(null, $stored($id + 2), 'a one-time purchase has none');
});

wallos_test('the API saves, keeps and clears a trial', function () {
    [$file, $db] = wallos_api_fixture();
    $set = 'subscriptions/set_subscriptions.php';
    $id = wallos_api_add_subscription($file, ['trial_end_date' => '2020-01-10']);
    assert_true(is_int($id), 'added');
    $edit = fn($fields) => wallos_api_call($file, $set, ['api_key' => 'key-alice', 'action' => 'edit', 'id' => $id] + $fields);
    $read = fn() => wallos_api_call($file, 'subscriptions/get_subscription.php', ['api_key' => 'key-alice', 'id' => $id])['subscription']['trial_end_date'] ?? null;

    assert_same('2020-01-10', $read(), 'read back');
    $edit(['price' => '12']);
    assert_same('2020-01-10', $read(), 'kept by an edit that does not mention it');
    foreach ([['trial_end_date' => '2020-01-16'], ['trial_end_date' => 'soon'], ['next_payment' => '2020-01-09']] as $bad) {
        assert_same('Invalid trial end date', $edit($bad)['title'] ?? null, 'refused: ' . json_encode($bad));
    }
    assert_same('Invalid trial end date', wallos_api_add_subscription($file, ['trial_end_date' => '2020-01-16'])['title'] ?? null, 'refused when adding');
    $edit(['trial_end_date' => '']);
    assert_same(null, $read(), 'cleared');
    $edit(['trial_end_date' => '2020-01-10']);
    $edit(['cycle' => '5']);
    assert_same(null, $read(), 'gone when it becomes a one-time purchase');
});

wallos_test('a trial survives cloning, CSV export and moving to another account', function () {
    require_once WALLOS_ROOT . '/includes/subscription_actions.php';
    require_once WALLOS_ROOT . '/includes/user_data_transfer.php';
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    wallos_test_create_user($db, 2, 'bob');
    $trial = free_trial_insert($db, ['name' => 'Trial', 'next_payment' => '2027-01-15', 'trial_end_date' => '2027-01-15']);
    $plain = free_trial_insert($db, ['name' => 'Plain', 'next_payment' => '2027-01-15']);
    $stored = fn($id) => $db->querySingle('SELECT trial_end_date FROM subscriptions WHERE id = ' . (int) $id);

    assert_same('2027-01-15', $stored(wallos_clone_subscription($db, 1, $trial)), 'cloned');
    assert_same(null, $stored(wallos_clone_subscription($db, 1, $plain)), 'no trial, none cloned');
    $db->exec("DELETE FROM subscriptions WHERE id NOT IN ($trial, $plain)");

    $rows = free_trial_web($file, 'subscriptions/export.php')['subscriptions'] ?? [];
    assert_same(['2027-01-15', ''], array_column($rows, 'Trial End Date'), 'CSV');

    $logos = WALLOS_TEST_TMP . '/trial-logos';
    @mkdir($logos, 0700, true);
    $data = json_decode(json_encode(wallos_export_user_data($db, 1, $logos)), true);
    $import = fn($data) => wallos_import_user_data($db, 2, json_encode($data), $logos);
    $imported = fn($name) => $db->querySingle("SELECT trial_end_date FROM subscriptions WHERE user_id = 2 AND name = '$name'");
    $import($data);
    assert_same('2027-01-15', $imported('Trial'), 'imported');
    assert_same(null, $imported('Plain'), 'without one');

    $bad = $data;
    $bad['subscriptions'][0]['trial_end_date'] = '2027-01-16';
    $message = null;
    try {
        $import($bad);
    } catch (WallosImportException $e) {
        $message = $e->getMessage();
    }
    assert_contains('trial_end_date must not be after next_payment', (string) $message, 'a trial ending after the first payment is refused');

    // A file exported before there were trials.
    foreach ($data['subscriptions'] as &$subscription) {
        unset($subscription['trial_end_date']);
    }
    unset($subscription);
    $import($data);
    assert_same(null, $imported('Trial'), 'older files still import');
});

wallos_test('the migration adds the column once and leaves what is there without a trial', function () {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec("CREATE TABLE subscriptions (id INTEGER, name TEXT); INSERT INTO subscriptions VALUES (1, 'Old')");
    require WALLOS_ROOT . '/migrations/000083.php';
    $db->exec("UPDATE subscriptions SET trial_end_date = '2027-01-15'");
    require WALLOS_ROOT . '/migrations/000083.php';
    assert_same('2027-01-15', $db->querySingle('SELECT trial_end_date FROM subscriptions'), 'running it again changes nothing');
    $db->exec("INSERT INTO subscriptions (id) VALUES (2)");
    assert_same(null, $db->querySingle('SELECT trial_end_date FROM subscriptions WHERE id = 2'), 'empty unless set');
});

wallos_test('every language has the trial texts', function () {
    foreach (glob(WALLOS_ROOT . '/includes/i18n/*.php') as $path) {
        $language = basename($path, '.php');
        if (in_array($language, ['getlang', 'languages'], true)) {
            continue;
        }
        $i18n = [];
        include $path;
        foreach (['trial_end_date', 'trial_end_help', 'trial_end_invalid', 'free_trial', 'free_trials'] as $key) {
            assert_true(!empty($i18n[$key]), "$language: $key");
        }
        assert_same(3, substr_count($i18n['notification_trial_line'] ?? '', '%s'), "$language: the reminder keeps its three values");
    }
});

wallos_test('category and folder totals leave a running trial out', function () {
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

$main = $mainCurrencyId;
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
foreach ([[10, "NULL"], [25, "'$tomorrow'"], [3, "'$today'"]] as [$price, $trialEnd]) {
    $db->exec("INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, folder_id, trial_end_date)
               VALUES ($userId, 'x', $price, $main, '$tomorrow', 3, 1, 0, 1, $trialEnd)");
}
$categories = [7 => []];
$rows = $db->query('SELECT * FROM subscriptions');
while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
    addCategoryMonthlyCost($categories, $row, [7], $main, $db);
}
$folders = calculateFolderStats($db, $userId, [1 => []], $main);
echo json_encode([$categories[7]['monthly_total'], $folders[1]['monthly_total']]);
PHP;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file), $output, $status);
    assert_same(0, $status, 'list helpers ran');
    // 10, and 3 from the trial that ended today. Not the 25 that start tomorrow.
    assert_equals([13, 13], json_decode(implode("\n", $output), true), 'category and folder total');
});
