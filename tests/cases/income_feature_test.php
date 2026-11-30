<?php

require_once WALLOS_ROOT . '/includes/income_payers.php';
require_once WALLOS_ROOT . '/includes/income_categories.php';
require_once WALLOS_ROOT . '/includes/upcoming_incomes.php';
require_once WALLOS_ROOT . '/includes/logo_cleanup.php';

function income_api_request($databaseFile, $endpoint, $post, $method = 'POST')
{
    $script = <<<'CODE'
chdir($argv[1] . '/api/income');
$db = new SQLite3($argv[2]);
$_POST = json_decode($argv[3], true);
$_REQUEST = $_POST;
$_SERVER['REQUEST_METHOD'] = $argv[4];
$source = file_get_contents($argv[5]);
$source = str_replace("require_once '../../includes/connect_endpoint.php';", '', $source);
eval('?>' . $source);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT)
        . ' ' . escapeshellarg($databaseFile)
        . ' ' . escapeshellarg(json_encode($post))
        . ' ' . escapeshellarg($method)
        . ' ' . escapeshellarg($endpoint));
    return json_decode($output, true);
}

wallos_test('migration 000073 creates income tables, indexes, and budget_from_income idempotently', function () {
    $db = wallos_test_open_database();

    foreach (['incomes', 'income_payers', 'income_categories', 'total_yearly_income'] as $table) {
        $exists = (bool) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='{$table}'");
        assert_true($exists, "table {$table} exists");
    }

    $indexes = [];
    $res = $db->query("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='incomes'");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $indexes[] = $row['name'];
    }
    assert_true(in_array('idx_incomes_user_inactive_next_payment', $indexes, true), 'list/calendar income index exists');
    assert_true(in_array('idx_incomes_user_notify_inactive', $indexes, true), 'notification income index exists');

    $col = $db->querySingle("SELECT name FROM pragma_table_info('user') WHERE name='budget_from_income'");
    assert_same('budget_from_income', $col, 'user.budget_from_income column exists');

    // Re-running migration 000073 must succeed cleanly
    require WALLOS_ROOT . '/migrations/000073.php';
    assert_same('budget_from_income', $db->querySingle("SELECT name FROM pragma_table_info('user') WHERE name='budget_from_income'"), 'migration 000073 is idempotent');

    $db->close();
});

wallos_test('automatic and manual confirmation mechanics work for recurring and one-time income', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $currencyId = wallos_test_currency_id(1, 0);

    $yesterday = (new DateTime('-1 day'))->format('Y-m-d');
    $tomorrow = (new DateTime('+1 day'))->format('Y-m-d');
    $today = (new DateTime('now'))->format('Y-m-d');

    // 1. Recurring automatic income (cycle 3, auto_renew 1, due yesterday)
    $db->exec("INSERT INTO incomes (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive)
               VALUES (1, 'Salary Auto', 3000, {$currencyId}, '{$yesterday}', 3, 1, 1, 0)");
    $autoRecurringId = $db->lastInsertRowID();

    // 2. Recurring manual income (cycle 3, auto_renew 0, due yesterday -> overdue!)
    $db->exec("INSERT INTO incomes (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive)
               VALUES (1, 'Freelance Manual', 800, {$currencyId}, '{$yesterday}', 3, 1, 0, 0)");
    $manualRecurringId = $db->lastInsertRowID();

    // 3. One-time automatic income (cycle 5, auto_renew 1, due yesterday -> auto-credited!)
    $db->exec("INSERT INTO incomes (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive)
               VALUES (1, 'Tax Refund Auto', 450, {$currencyId}, '{$yesterday}', 5, 1, 1, 0)");
    $autoOneTimeId = $db->lastInsertRowID();

    // 4. One-time manual income (cycle 5, auto_renew 0, due yesterday -> awaits confirmation!)
    $db->exec("INSERT INTO incomes (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive)
               VALUES (1, 'Client Bonus Manual', 500, {$currencyId}, '{$yesterday}', 5, 1, 0, 0)");
    $manualOneTimePastId = $db->lastInsertRowID();

    // 5. Future one-time automatic income (cycle 5, auto_renew 1, due tomorrow -> upcoming!)
    $db->exec("INSERT INTO incomes (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive)
               VALUES (1, 'Future Gift', 200, {$currencyId}, '{$tomorrow}', 5, 1, 1, 0)");
    $futureOneTimeId = $db->lastInsertRowID();

    assert_true(isIncomeReceived(null, 5, 1, $yesterday, 1), 'due auto one-time income is considered received');
    assert_same(false, isIncomeReceived(null, 5, 1, $yesterday, 0), 'due manual one-time income stays pending until confirmed');
    assert_same(false, isIncomeReceived(null, 5, 1, $tomorrow, 1), 'future auto one-time income stays pending before date');
    assert_true(isIncomeReceived($today, 5, 1, $tomorrow, 0), 'manually marked one-time income is received');

    // Overdue incomes should contain the two unconfirmed manual past items (#2 and #4)
    $overdue = get_overdue_incomes($db, 1);
    $overdueNames = array_column($overdue, 'name');
    assert_same(['Freelance Manual', 'Client Bonus Manual'], $overdueNames, 'overdue incomes include manual recurring and manual one-time');

    // Upcoming incomes should include the future unreceived one-time item (#5)
    $upcoming = get_upcoming_incomes($db, 1, 10);
    assert_same(['Future Gift'], array_column($upcoming, 'name'), 'upcoming incomes include future unreceived one-time');

    // Simulate updatenextpayment cron logic
    require_once WALLOS_ROOT . '/includes/payment_schedule.php';
    $nowDt = new DateTime();
    $nextSalaryDate = wallos_advance_payment($yesterday, 1, 3, $nowDt)->format('Y-m-d');
    $db->exec("UPDATE incomes SET next_payment = '{$nextSalaryDate}' WHERE id = {$autoRecurringId}");
    $db->exec("UPDATE incomes SET paid_at = next_payment WHERE cycle = 5 AND auto_renew = 1 AND inactive = 0 AND paid_at IS NULL AND next_payment <= '{$today}'");

    assert_true($db->querySingle("SELECT next_payment FROM incomes WHERE id = {$autoRecurringId}") > $today, 'auto recurring income advanced');
    assert_same($yesterday, $db->querySingle("SELECT paid_at FROM incomes WHERE id = {$autoOneTimeId}"), 'auto one-time income persisted paid_at');
    assert_same(null, $db->querySingle("SELECT paid_at FROM incomes WHERE id = {$manualOneTimePastId}"), 'manual one-time income untouched by cron');

    $db->close();
});

wallos_test('stats_calculations computes net balance and respects budget_from_income', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $currencyId = wallos_test_currency_id(1, 0);

    $db->exec("INSERT INTO categories (id, name, `order`, user_id) VALUES (500, 'Work', 1, 1)");
    $db->exec("INSERT INTO household (id, name, user_id) VALUES (500, 'Alice', 1)");
    $db->exec("INSERT INTO payment_methods (id, name, icon, enabled, user_id) VALUES (500, 'Bank', 'banktransfer.png', 1, 1)");

    // Active monthly subscription of 400 EUR
    $next = (new DateTime('+5 days'))->format('Y-m-d');
    $db->exec("INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive, category_id, payer_user_id, payment_method_id)
               VALUES (1, 'Rent Share', 400, {$currencyId}, '{$next}', 3, 1, 1, 0, 500, 500, 500)");

    // Active monthly income of 2500 EUR
    $db->exec("INSERT INTO incomes (user_id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, inactive, category_id, payer_user_id, payment_method_id)
               VALUES (1, 'Main Salary', 2500, {$currencyId}, '{$next}', 3, 1, 1, 0, 500, 500, 500)");
    $incId = $db->lastInsertRowID();
    saveIncomePayers($db, $incId, [500]);
    saveIncomeCategories($db, $incId, [500]);

    // Enable budget_from_income while manual budget is 900
    $db->exec("UPDATE user SET budget = 900, budget_from_income = 1 WHERE id = 1");
    $db->close();

    $script = <<<'CODE'
chdir($argv[1]);
$db = new SQLite3($argv[2]);
$userId = 1;
$userData = $db->querySingle("SELECT * FROM user WHERE id = 1", true);
require 'includes/i18n/languages.php';
require 'includes/i18n/getlang.php';
require 'includes/i18n/en.php';
$lang = 'en';
require 'includes/stats_calculations.php';
$db->close();
echo json_encode([
    'totalIncomePerMonth' => $totalIncomePerMonth,
    'totalCostPerMonth' => $totalCostPerMonth,
    'netMonthlyBalance' => $netMonthlyBalance,
    'monthlyBudget' => $monthlyBudget ?? 0,
    'monthlyBudgetLeft' => $monthlyBudgetLeft ?? 0,
]);
CODE;

    $output = shell_exec(
        escapeshellarg(PHP_BINARY)
        . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT)
        . ' ' . escapeshellarg($file)
    );
    $res = json_decode($output, true);

    assert_equals(2500.0, $res['totalIncomePerMonth'] ?? null, 'monthly income calculated');
    assert_equals(400.0, $res['totalCostPerMonth'] ?? null, 'monthly cost calculated');
    assert_equals(2100.0, $res['netMonthlyBalance'] ?? null, 'net monthly balance is income minus cost');
    assert_equals(2500.0, $res['monthlyBudget'] ?? null, 'budget_from_income overrides effective monthly budget with active income');
    assert_equals(2100.0, $res['monthlyBudgetLeft'] ?? null, 'remaining budget reflects income-derived budget minus cost');
});

wallos_test('REST API creates, lists, marks received, and computes monthly income & net balance', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("UPDATE user SET api_key='inc-api-key' WHERE id=1");
    $currencyId = wallos_test_currency_id(1, 0);
    $db->exec("INSERT INTO categories (id, name, `order`, user_id) VALUES (500, 'Salary', 1, 1)");
    $db->exec("INSERT INTO household (id, name, user_id) VALUES (500, 'Alice', 1)");
    $db->exec("INSERT INTO payment_methods (id, name, icon, enabled, user_id) VALUES (500, 'SEPA', 'sepa.png', 1, 1)");
    $db->close();

    // Add recurring income
    $addRecurring = income_api_request($file, 'set_incomes.php', [
        'api_key' => 'inc-api-key',
        'action' => 'add',
        'name' => 'Monthly Salary',
        'price' => '3200.00',
        'currency_id' => $currencyId,
        'cycle' => '3',
        'frequency' => '1',
        'next_payment' => '2026-12-15',
        'auto_renew' => '1',
        'category_id' => '500',
        'payer_user_id' => '500',
        'payment_method_id' => '500',
    ]);
    assert_same(true, $addRecurring['success'] ?? false, 'API adds recurring income');
    $recId = $addRecurring['incomeId'] ?? 0;

    // Add manual one-time income (preserving auto_renew = 0 and cycle = 5)
    $addOneTime = income_api_request($file, 'set_incomes.php', [
        'api_key' => 'inc-api-key',
        'action' => 'add',
        'name' => 'Year-end Bonus',
        'price' => '1000.00',
        'currency_id' => $currencyId,
        'cycle' => '5',
        'next_payment' => '2026-12-20',
        'auto_renew' => '0',
        'category_id' => '500',
        'payer_user_id' => '500',
        'payment_method_id' => '500',
    ]);
    assert_same(true, $addOneTime['success'] ?? false, 'API adds one-time income');
    $oneTimeId = $addOneTime['incomeId'] ?? 0;

    // Mark one-time income as received via API
    $markRes = income_api_request($file, 'mark_received.php', [
        'api_key' => 'inc-api-key',
        'id' => $oneTimeId,
    ]);
    assert_same(true, $markRes['success'] ?? false, 'API marks one-time income as received');

    // Verify get_income reflects received = 1
    $getOne = income_api_request($file, 'get_income.php', [
        'api_key' => 'inc-api-key',
        'id' => $oneTimeId,
    ], 'GET');
    assert_same(1, $getOne['income']['received'] ?? 0, 'one-time income reports received = 1');

    // Monthly income summary for Dec 2026 (3200 + 1000 = 4200)
    $monthly = income_api_request($file, 'get_monthly_income.php', [
        'api_key' => 'inc-api-key',
        'month' => 12,
        'year' => 2026,
    ], 'GET');
    assert_same('4200.00', $monthly['monthly_income'] ?? '', 'monthly income sums recurring and one-time occurrences in month');

    // Unmark one-time income
    $unmarkRes = income_api_request($file, 'mark_received.php', [
        'api_key' => 'inc-api-key',
        'id' => $oneTimeId,
        'received' => 0,
    ]);
    assert_same(true, $unmarkRes['success'] ?? false, 'API unmarks income');

    // Delete recurring income
    $delRes = income_api_request($file, 'set_incomes.php', [
        'api_key' => 'inc-api-key',
        'action' => 'delete',
        'id' => $recId,
    ]);
    assert_same(true, $delRes['success'] ?? false, 'API deletes income');
});

wallos_test('logo cleanup preserves logo files still referenced by incomes', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    $currencyId = wallos_test_currency_id(1, 0);

    $logosDir = WALLOS_TEST_TMP . '/income-logos-' . uniqid('', true);
    mkdir($logosDir, 0700, true);
    $logoFile = $logosDir . '/employer.png';
    file_put_contents($logoFile, 'png');

    $db->exec("INSERT INTO incomes (user_id, name, logo, price, currency_id, next_payment, cycle, frequency, inactive)
               VALUES (1, 'Employer', 'employer.png', 2000, {$currencyId}, '2026-12-01', 3, 1, 0)");

    deleteLogoFileIfUnused($db, 'employer.png', $logosDir);
    assert_true(is_file($logoFile), 'logo referenced by income is kept');

    $db->exec("DELETE FROM incomes WHERE user_id = 1");
    deleteLogoFileIfUnused($db, 'employer.png', $logosDir);
    assert_same(false, is_file($logoFile), 'logo removed once no income or subscription references it');

    @rmdir($logosDir);
    $db->close();
});
