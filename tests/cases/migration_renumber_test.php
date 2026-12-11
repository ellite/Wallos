<?php

/*
 * Upstream took 000062 and 000063 (paid_at, folders), then 000069 and 000070
 * (frequency repair, login_attempts), then v5.13.0 took 000071
 * (ai_settings.selected) and 000072 (user.local_password_set). v6.0.0 took
 * 000073 (user.id AUTOINCREMENT) through 000078 (one yearly-cost row per day).
 * This branch had used 000073 and 000074 for widget columns and the dashboard
 * layout.
 *
 * The runner records filenames, so an install that already stored an old name
 * never executes the upstream file that now uses it. 000079 re-runs the
 * skipped files and applies upstream 000071 through 000078 only when the
 * column, index, or table is missing (or, for the data repairs, only to rows
 * that still have the old shape). 000071.php and 000072.php themselves stay
 * the upstream statements: a bare ALTER TABLE / CREATE UNIQUE INDEX throws on
 * a database that already has them. 000073.php through 000078.php stay the
 * upstream files too.
 */

function wallos_test_migration_count($db, $number)
{
    return (int) $db->querySingle("SELECT COUNT(*) FROM migrations WHERE migration = 'migrations/{$number}.php'");
}

function wallos_test_forget_migrations($db, array $numbers)
{
    if ($numbers === []) {
        return;
    }

    $names = array_map(function ($number) {
        return "migrations/{$number}.php";
    }, $numbers);
    $quoted = implode(', ', array_map(function ($name) {
        return "'" . $name . "'";
    }, $names));
    $db->exec('DELETE FROM migrations WHERE migration IN (' . $quoted . ')');
}

function wallos_test_strip_user_autoincrement($db)
{
    $sql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
    assert_true(is_string($sql) && stripos($sql, 'AUTOINCREMENT') !== false, 'the fresh user table uses AUTOINCREMENT');

    $plain = preg_replace('/\s+AUTOINCREMENT/i', '', $sql, 1);
    assert_true(is_string($plain) && stripos($plain, 'AUTOINCREMENT') === false, 'AUTOINCREMENT can be removed from the stored definition');

    assert_true($db->exec('ALTER TABLE user RENAME TO user_plainpk') !== false, 'user can be renamed');
    assert_true($db->exec($plain) !== false, 'user can be recreated without AUTOINCREMENT');
    assert_true($db->exec('INSERT INTO user SELECT * FROM user_plainpk') !== false, 'user rows survive the rebuild');
    assert_true($db->exec('DROP TABLE user_plainpk') !== false, 'the temporary user table can be dropped');
}

wallos_test('widget migrations follow upstream 000078', function () {
    $numbers = [];
    foreach (glob(WALLOS_ROOT . '/migrations/*.php') ?: [] as $file) {
        $base = basename($file, '.php');
        assert_true(preg_match('/^\d{6}$/', $base) === 1, $base . ' is a six-digit migration name');
        $numbers[] = $base;
    }
    sort($numbers);
    assert_same($numbers, array_values(array_unique($numbers)), 'migration numbers are unique');
    assert_same('000080', $numbers[count($numbers) - 1], 'latest migration is 000080');
    foreach (['000071', '000072', '000073', '000074', '000075', '000076', '000077', '000078', '000079', '000080'] as $number) {
        assert_true(in_array($number, $numbers, true), $number . ' exists');
    }

    $paid = file_get_contents(WALLOS_ROOT . '/migrations/000062.php');
    $folders = file_get_contents(WALLOS_ROOT . '/migrations/000063.php');
    $repair = file_get_contents(WALLOS_ROOT . '/migrations/000069.php');
    $throttle = file_get_contents(WALLOS_ROOT . '/migrations/000070.php');
    $providers = file_get_contents(WALLOS_ROOT . '/migrations/000071.php');
    $passwords = file_get_contents(WALLOS_ROOT . '/migrations/000072.php');
    $autoincrement = file_get_contents(WALLOS_ROOT . '/migrations/000073.php');
    $calendar = file_get_contents(WALLOS_ROOT . '/migrations/000074.php');
    $anchor = file_get_contents(WALLOS_ROOT . '/migrations/000075.php');
    $signIn = file_get_contents(WALLOS_ROOT . '/migrations/000076.php');
    $noCategory = file_get_contents(WALLOS_ROOT . '/migrations/000077.php');
    $yearly = file_get_contents(WALLOS_ROOT . '/migrations/000078.php');
    $widgets = file_get_contents(WALLOS_ROOT . '/migrations/000079.php');
    $layout = file_get_contents(WALLOS_ROOT . '/migrations/000080.php');

    assert_contains('paid_at', $paid, '000062 adds paid_at');
    assert_not_contains('dashboard_widget', $paid, '000062 is not the widget migration');
    assert_contains('folders', $folders, '000063 creates folders');
    assert_not_contains('dashboard_widget_layout', $folders, '000063 is not the layout migration');
    assert_contains('frequency = 1', $repair, '000069 repairs frequency');
    assert_not_contains('dashboard_widget', $repair, '000069 is not the widget migration');
    assert_contains('login_attempts', $throttle, '000070 creates login_attempts');
    assert_not_contains('dashboard_widget_layout', $throttle, '000070 is not the layout migration');
    assert_contains('ADD COLUMN selected', $providers, '000071 adds the selected provider flag');
    assert_contains('ai_settings_selected_user', $providers, '000071 adds the one-active-provider index');
    assert_not_contains('dashboard_widget', $providers, '000071 is not the widget migration');
    assert_contains('local_password_set', $passwords, '000072 adds the local password flag');
    assert_not_contains('dashboard_widget_layout', $passwords, '000072 is not the layout migration');

    assert_contains('AUTOINCREMENT', $autoincrement, '000073 rebuilds user with AUTOINCREMENT');
    assert_not_contains('dashboard_widget', $autoincrement, '000073 is not the widget migration');
    assert_contains('ical_token', $calendar, '000074 adds the calendar token');
    assert_not_contains('dashboard_widget_layout', $calendar, '000074 is not the layout migration');
    assert_contains('anchor_date', $anchor, '000075 adds the billing anchor');
    assert_not_contains('dashboard_widget', $anchor, '000075 is not the widget migration');
    assert_contains('app_sign_in_codes', $signIn, '000076 creates app sign-in codes');
    assert_contains('subscription_categories', $noCategory, '000077 drops a redundant no-category link');
    assert_contains('total_yearly_cost', $yearly, '000078 keeps one cost row per day');

    assert_contains("require __DIR__ . '/000060.php'", $widgets, '000079 still repairs the older 000060 collision');
    assert_contains("require __DIR__ . '/000061.php'", $widgets, '000079 re-applies skipped categories');
    assert_contains("require __DIR__ . '/000062.php'", $widgets, '000079 re-applies skipped paid_at');
    assert_contains("require __DIR__ . '/000063.php'", $widgets, '000079 re-applies skipped folders');
    assert_contains("require __DIR__ . '/000069.php'", $widgets, '000079 re-applies skipped frequency repair');
    assert_contains("require __DIR__ . '/000070.php'", $widgets, '000079 re-applies skipped login_attempts');
    assert_not_contains("require __DIR__ . '/000071.php'", $widgets, '000079 does not blindly re-run upstream 000071');
    assert_not_contains("require __DIR__ . '/000072.php'", $widgets, '000079 does not blindly re-run upstream 000072');
    assert_contains("stripos(\$userSql, 'AUTOINCREMENT') === false", $widgets, '000079 checks AUTOINCREMENT before requiring 000073');
    assert_contains("require __DIR__ . '/000073.php'", $widgets, '000079 re-applies the user id rebuild when it is missing');
    $guard = strpos($widgets, "stripos(\$userSql, 'AUTOINCREMENT') === false");
    $rebuild = strpos($widgets, "require __DIR__ . '/000073.php'");
    assert_true($guard !== false && $rebuild !== false && $guard < $rebuild, '000073 is required only after the AUTOINCREMENT check');
    assert_contains("pragma_table_info('ai_settings') WHERE name = 'selected'", $widgets, '000079 checks the selected column before altering');
    assert_contains('ai_settings_selected_user', $widgets, '000079 creates the provider index only when missing');
    assert_contains("pragma_table_info('user') WHERE name = 'local_password_set'", $widgets, '000079 checks the password flag before altering');
    assert_contains("pragma_table_info('user') WHERE name = 'ical_token'", $widgets, '000079 checks the calendar token before altering');
    assert_contains('user_ical_token', $widgets, '000079 creates the calendar token index only when missing');
    assert_contains("pragma_table_info('subscriptions')", $widgets, '000079 checks subscription columns before the anchor backfill');
    assert_contains('anchor_date', $widgets, '000079 re-applies the billing anchor');
    assert_contains("sqlite_master WHERE type = 'table' AND name = 'app_sign_in_codes'", $widgets, '000079 checks the sign-in table before creating it');
    assert_contains("sqlite_master WHERE type = 'table' AND name = 'subscription_categories'", $widgets, '000079 checks the category link table before cleaning it');
    assert_contains("sqlite_master WHERE type = 'table' AND name = 'total_yearly_cost'", $widgets, '000079 checks the cost table before deduplicating it');
    assert_contains('dashboard_widget_overdue', $widgets, '000079 adds the widget flags');
    assert_contains('payment_methods', $widgets, '000079 adds payment method budgets');
    assert_contains('dashboard_widget_layout', $layout, '000080 adds the layout column');
    assert_contains("pragma_table_info('settings') WHERE name = 'dashboard_widget_layout'", $layout, '000080 adds the layout column only when missing');
});

wallos_test('a fresh database has upstream schema and widget columns', function () {
    $db = wallos_test_open_database();

    $userSql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
    assert_true(is_string($userSql) && stripos($userSql, 'AUTOINCREMENT') !== false, 'fresh install never reuses a user id');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('user') WHERE name = 'ical_token'"),
        'fresh install has a calendar token');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_ical_token'"),
        'fresh install has one calendar token per account');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'anchor_date'"),
        'fresh install remembers the billing day');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_sign_in_codes'"),
        'fresh install has app sign-in codes');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('ai_settings') WHERE name = 'selected'"),
        'fresh install selects an AI provider');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'ai_settings_selected_user'"),
        'fresh install has one active provider per user');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('user') WHERE name = 'local_password_set'"),
        'fresh install tracks whether a local password was set');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('settings') WHERE name = 'dashboard_widget_overdue'"),
        'fresh install has widget flags');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('settings') WHERE name = 'dashboard_widget_layout'"),
        'fresh install has the widget layout');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('payment_methods') WHERE name = 'budget'"),
        'fresh install has payment method budgets');
    foreach (['000071', '000072', '000073', '000074', '000075', '000076', '000077', '000078', '000079', '000080'] as $number) {
        assert_same(1, wallos_test_migration_count($db, $number), $number . ' is recorded once on a fresh install');
    }

    ob_start();
    require WALLOS_ROOT . '/includes/run_migrations.php';
    ob_end_clean();

    assert_same(1, wallos_test_migration_count($db, '000079'), 'a second migrate does not record 000079 again');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'ai_settings_selected_user'"),
        'a second migrate does not duplicate the provider index');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_ical_token'"),
        'a second migrate does not duplicate the calendar token index');

    $db->close();
});

wallos_test('an install that already recorded this branch\'s 000073 and 000074 gains the upstream schema and keeps widget data', function () {
    $db = wallos_test_open_database();

    // Those filenames were widget migrations on this branch, so the runner will
    // not execute upstream's user-id and calendar-token files. 000075 through
    // 000078 are new filenames and do run. Remove the schema those files would
    // have added, and the schema of the earlier filenames this branch also
    // occupied. Leave 000077 and 000078 recorded: their statements need tables
    // that 000079 restores, and the real upgrade still has those tables from
    // the previous widget migration.
    assert_true($db->exec('DROP INDEX IF EXISTS ai_settings_selected_user') !== false, 'provider index can be removed');
    assert_true($db->exec('ALTER TABLE ai_settings DROP COLUMN selected') !== false, 'selected can be removed to simulate the old branch database');
    assert_true($db->exec('ALTER TABLE user DROP COLUMN local_password_set') !== false, 'local_password_set can be removed');
    assert_true($db->exec('DROP INDEX IF EXISTS user_ical_token') !== false, 'calendar token index can be removed');
    assert_true($db->exec('ALTER TABLE user DROP COLUMN ical_token') !== false, 'ical_token can be removed');
    assert_true($db->exec('ALTER TABLE subscriptions DROP COLUMN anchor_date') !== false, 'anchor_date can be removed');
    assert_true($db->exec('DROP TABLE app_sign_in_codes') !== false, 'app_sign_in_codes can be removed');
    assert_true($db->exec('ALTER TABLE subscriptions DROP COLUMN paid_at') !== false, 'paid_at can be removed');
    assert_true($db->exec('ALTER TABLE subscriptions DROP COLUMN folder_id') !== false, 'folder_id can be removed');
    assert_true($db->exec('DROP TABLE folders') !== false, 'folders can be removed');
    assert_true($db->exec('DROP TABLE subscription_payers') !== false, 'subscription_payers can be removed');
    assert_true($db->exec('DROP TABLE subscription_categories') !== false, 'subscription_categories can be removed');
    assert_true($db->exec('DROP TABLE login_attempts') !== false, 'login_attempts can be removed');
    wallos_test_strip_user_autoincrement($db);
    wallos_test_forget_migrations($db, ['000075', '000076', '000079', '000080']);

    $db->exec("INSERT INTO user (id, username, email, password, main_currency, budget_period_type, budget_period_anchor_date)
               VALUES (1, 'tester', 't@example.com', 'x', 1, 'semimonthly', '2026-01-01')");
    $db->exec("INSERT INTO user (id, username, email, password, main_currency)
               VALUES (2, 'local', 'local@example.com', 'x', 1)");
    $db->exec('UPDATE user SET use_custom_period = 1, budget_period_second_day = 28, oidc_sub = \'linked\' WHERE id = 1');

    $db->exec("INSERT INTO subscriptions (name, price, currency_id, next_payment, cycle, frequency, auto_renew, user_id)
               VALUES ('Zero', 1, 1, '2026-11-01', 1, 0, 1, 1)");
    $db->exec("INSERT INTO subscriptions (name, price, currency_id, next_payment, cycle, frequency, auto_renew, user_id)
               VALUES ('Missing', 1, 1, '2026-11-01', 3, NULL, 1, 1)");
    $db->exec("INSERT INTO subscriptions (name, price, currency_id, next_payment, cycle, frequency, auto_renew, user_id)
               VALUES ('Once', 1, 1, '2026-11-01', 5, 2, 1, 1)");
    $db->exec("INSERT INTO subscriptions (name, price, currency_id, next_payment, cycle, frequency, auto_renew, user_id)
               VALUES ('Keep', 1, 1, '2026-11-01', 4, 366, 1, 1)");
    $db->exec("INSERT INTO ai_settings (user_id, type, enabled, api_key, model, run_schedule)
               VALUES (1, 'chatgpt', 0, 'older-key', 'older-model', 'weekly'),
                      (1, 'gemini', 1, 'newer-key', 'newer-model', 'monthly')");

    $db->exec('UPDATE payment_methods SET budget = 42.5 WHERE id = 1');
    $layout = '{"widgets":["keep-me"]}';
    $stmt = $db->prepare('UPDATE settings SET dashboard_widget_layout = :layout, dashboard_widget_overdue = 0');
    $stmt->bindValue(':layout', $layout, SQLITE3_TEXT);
    $stmt->execute();
    $olderProvider = (int) $db->querySingle("SELECT MIN(id) FROM ai_settings WHERE user_id = 1");

    ob_start();
    require WALLOS_ROOT . '/includes/run_migrations.php';
    ob_end_clean();

    $userSql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
    assert_true(is_string($userSql) && stripos($userSql, 'AUTOINCREMENT') !== false,
        'AUTOINCREMENT is applied even though migrations/000073.php was already recorded');
    assert_same('tester', $db->querySingle('SELECT username FROM user WHERE id = 1'), 'the rebuilt user table keeps its rows');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('user') WHERE name = 'ical_token'"),
        'ical_token is applied even though migrations/000074.php was already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_ical_token'"),
        'the calendar token index is created with the column');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'anchor_date'"),
        'anchor_date is applied');
    assert_same('2026-11-01', $db->querySingle("SELECT anchor_date FROM subscriptions WHERE name = 'Keep'"),
        'a missing anchor falls back to the next payment');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_sign_in_codes'"),
        'app_sign_in_codes is applied');

    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'paid_at'"),
        'paid_at is applied even though migrations/000062.php was already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'folders'"),
        'folders is applied even though migrations/000063.php was already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'folder_id'"),
        'folder_id is applied with folders');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'subscription_payers'"),
        'subscription_payers is applied even though migrations/000060.php was already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'subscription_categories'"),
        'subscription_categories is applied even though migrations/000061.php was already recorded');

    assert_same(0, (int) $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE frequency IS NULL OR frequency < 1'),
        'frequency repair runs even though migrations/000069.php was already recorded');
    assert_same(1, (int) $db->querySingle("SELECT frequency FROM subscriptions WHERE name = 'Zero'"),
        'a zero frequency becomes 1');
    assert_same(1, (int) $db->querySingle("SELECT frequency FROM subscriptions WHERE name = 'Missing'"),
        'a null frequency becomes 1');
    assert_same(0, (int) $db->querySingle("SELECT auto_renew FROM subscriptions WHERE name = 'Once'"),
        'a one-time purchase cannot stay on auto-renew');
    assert_same(2, (int) $db->querySingle("SELECT frequency FROM subscriptions WHERE name = 'Once'"),
        'a valid one-time frequency is not rewritten');
    assert_same(366, (int) $db->querySingle("SELECT frequency FROM subscriptions WHERE name = 'Keep'"),
        'a valid frequency is preserved');
    assert_same(1, (int) $db->querySingle("SELECT auto_renew FROM subscriptions WHERE name = 'Keep'"),
        'auto-renew on a normal cycle is preserved');

    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'login_attempts'"),
        'login_attempts is created even though migrations/000070.php was already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_login_attempts_ip'"),
        'login_attempts index is created with the table');

    assert_same($olderProvider, (int) $db->querySingle('SELECT id FROM ai_settings WHERE user_id = 1 AND selected = 1'),
        'the previously used provider row is selected');
    assert_same(1, (int) $db->querySingle('SELECT COUNT(*) FROM ai_settings WHERE user_id = 1 AND selected = 1'),
        'only one provider is selected');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'ai_settings_selected_user'"),
        'the one-active-provider index is created');
    assert_same(null, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'),
        'a legacy OIDC account does not pretend the password was chosen locally');
    assert_same(1, (int) $db->querySingle('SELECT local_password_set FROM user WHERE id = 2'),
        'a local account keeps the default known-password flag');

    assert_equals(42.5, (float) $db->querySingle('SELECT budget FROM payment_methods WHERE id = 1'),
        'payment method budget is not reset');
    assert_same($layout, $db->querySingle('SELECT dashboard_widget_layout FROM settings LIMIT 1'),
        'dashboard layout JSON is not cleared');
    assert_same(0, (int) $db->querySingle('SELECT dashboard_widget_overdue FROM settings LIMIT 1'),
        'a hidden widget flag is not turned back on');
    assert_same(1, (int) $db->querySingle('SELECT use_custom_period FROM user WHERE id = 1'),
        'pay-period opt-in is preserved');
    assert_same(28, (int) $db->querySingle('SELECT budget_period_second_day FROM user WHERE id = 1'),
        'second payday is preserved');

    foreach (['000060', '000062', '000063', '000069', '000070', '000071', '000072', '000073', '000074', '000077', '000078'] as $number) {
        assert_same(1, wallos_test_migration_count($db, $number), $number . ' stays recorded once');
    }
    foreach (['000075', '000076', '000079', '000080'] as $number) {
        assert_same(1, wallos_test_migration_count($db, $number), $number . ' is recorded once');
    }

    ob_start();
    require WALLOS_ROOT . '/includes/run_migrations.php';
    ob_end_clean();
    require WALLOS_ROOT . '/migrations/000079.php';
    require WALLOS_ROOT . '/migrations/000080.php';

    assert_same(1, wallos_test_migration_count($db, '000079'), '000079 is not recorded twice');
    assert_equals(42.5, (float) $db->querySingle('SELECT budget FROM payment_methods WHERE id = 1'),
        'a second migrate leaves the budget in place');
    assert_same(366, (int) $db->querySingle("SELECT frequency FROM subscriptions WHERE name = 'Keep'"),
        'a second migrate leaves a valid frequency in place');
    assert_same($olderProvider, (int) $db->querySingle('SELECT id FROM ai_settings WHERE user_id = 1 AND selected = 1'),
        'a second migrate leaves the selected provider in place');
    assert_same(null, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'),
        'a second migrate does not rewrite the OIDC password flag');
    assert_same('2026-11-01', $db->querySingle("SELECT anchor_date FROM subscriptions WHERE name = 'Keep'"),
        'a second migrate leaves the billing anchor in place');
    assert_same('tester', $db->querySingle('SELECT username FROM user WHERE id = 1'),
        'a second migrate does not rebuild the user table again');

    $db->close();
});

wallos_test('000079 re-applies upstream 000073 through 000078 when those filenames are already recorded', function () {
    $db = wallos_test_open_database();

    assert_true($db->exec('DROP INDEX IF EXISTS user_ical_token') !== false, 'calendar token index can be removed');
    assert_true($db->exec('ALTER TABLE user DROP COLUMN ical_token') !== false, 'ical_token can be removed');
    assert_true($db->exec('ALTER TABLE subscriptions DROP COLUMN anchor_date') !== false, 'anchor_date can be removed');
    assert_true($db->exec('DROP TABLE app_sign_in_codes') !== false, 'app_sign_in_codes can be removed');
    wallos_test_strip_user_autoincrement($db);
    wallos_test_forget_migrations($db, ['000079', '000080']);

    $db->exec("INSERT INTO user (id, username, email, password, main_currency) VALUES (7, 'keeper', 'k@example.com', 'x', 1)");
    $db->exec("INSERT INTO categories (id, name, user_id) VALUES (9001, 'No category', 7), (9002, 'Streaming', 7)");
    $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, user_id, category_id)
               VALUES (70, 'Netflix', 10, 1, '2026-11-01', 3, 1, 1, 7, 9001)");
    $db->exec('INSERT INTO subscription_categories (subscription_id, category_id) VALUES (70, 9001), (70, 9002)');
    $db->exec("INSERT INTO total_yearly_cost (user_id, date, cost, currency) VALUES
        (7, '2026-11-30', 10, 1), (7, '2026-11-30', 11, 1), (7, '2026-12-07', 12, 1)");
    $db->exec('UPDATE payment_methods SET budget = 42.5 WHERE id = 1');
    $keptAnchor = '2031-05-31';

    ob_start();
    require WALLOS_ROOT . '/includes/run_migrations.php';
    ob_end_clean();

    $userSql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
    assert_true(is_string($userSql) && stripos($userSql, 'AUTOINCREMENT') !== false,
        '000079 rebuilds user when 000073 is already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('user') WHERE name = 'ical_token'"),
        '000079 adds ical_token when 000074 is already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_ical_token'"),
        '000079 adds the calendar token index when 000074 is already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'anchor_date'"),
        '000079 adds anchor_date when 000075 is already recorded');
    assert_same('2026-11-01', $db->querySingle('SELECT anchor_date FROM subscriptions WHERE id = 70'),
        '000079 backfills a missing anchor when 000075 is already recorded');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_sign_in_codes'"),
        '000079 creates app_sign_in_codes when 000076 is already recorded');
    assert_same(0, (int) $db->querySingle('SELECT COUNT(*) FROM subscription_categories WHERE subscription_id = 70 AND category_id = 9001'),
        '000079 drops the redundant no-category link when 000077 is already recorded');
    assert_same(9002, (int) $db->querySingle('SELECT category_id FROM subscriptions WHERE id = 70'),
        '000079 leaves the category that was actually picked');
    assert_same(2, (int) $db->querySingle('SELECT COUNT(*) FROM total_yearly_cost WHERE user_id = 7'),
        '000079 removes the duplicate daily cost when 000078 is already recorded');
    assert_same(11.0, (float) $db->querySingle("SELECT cost FROM total_yearly_cost WHERE user_id = 7 AND date = '2026-11-30'"),
        '000079 keeps the later cost row');
    assert_equals(42.5, (float) $db->querySingle('SELECT budget FROM payment_methods WHERE id = 1'),
        're-applying upstream schema does not reset a payment method budget');

    foreach (['000073', '000074', '000075', '000076', '000077', '000078'] as $number) {
        assert_same(1, wallos_test_migration_count($db, $number), $number . ' stays recorded and is not run as its own file');
    }
    assert_same(1, wallos_test_migration_count($db, '000079'), '000079 is recorded once');

    $db->exec("UPDATE subscriptions SET anchor_date = '" . $keptAnchor . "' WHERE id = 70");
    require WALLOS_ROOT . '/migrations/000079.php';
    assert_same($keptAnchor, $db->querySingle('SELECT anchor_date FROM subscriptions WHERE id = 70'),
        'running 000079 again does not replace an anchor that is already set');
    assert_same(2, (int) $db->querySingle('SELECT COUNT(*) FROM total_yearly_cost WHERE user_id = 7'),
        'running 000079 again does not delete the remaining cost rows');

    $db->close();
});

wallos_test('an upstream database gains widget columns without reapplying 000071 or 000072', function () {
    $db = wallos_test_open_database();
    $db->enableExceptions(true);

    try {
        require WALLOS_ROOT . '/migrations/000071.php';
        assert_true(false, '000071 must throw when selected already exists');
    } catch (Throwable $error) {
        assert_contains('selected', $error->getMessage(), '000071 fails on a duplicate selected column');
    }
    try {
        require WALLOS_ROOT . '/migrations/000072.php';
        assert_true(false, '000072 must throw when local_password_set already exists');
    } catch (Throwable $error) {
        assert_contains('local_password_set', $error->getMessage(), '000072 fails on a duplicate password column');
    }

    $db->exec("INSERT INTO user (id, username, email, password, main_currency)
               VALUES (1, 'tester', 't@example.com', 'x', 1)");
    $db->exec("UPDATE user SET oidc_sub = 'linked', local_password_set = 0, ical_token = 'keep-token' WHERE id = 1");
    $db->exec("INSERT INTO ai_settings (user_id, type, enabled, api_key, model, run_schedule, selected)
               VALUES (1, 'chatgpt', 1, 'older-key', 'older-model', 'weekly', 0),
                      (1, 'gemini', 1, 'newer-key', 'newer-model', 'monthly', 1)");
    $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, auto_renew, user_id, anchor_date)
               VALUES (80, 'Kept', 10, 1, '2026-11-01', 3, 1, 1, 1, '2030-01-31')");
    $activeProvider = (int) $db->querySingle('SELECT id FROM ai_settings WHERE user_id = 1 AND selected = 1');
    $olderProvider = (int) $db->querySingle('SELECT MIN(id) FROM ai_settings WHERE user_id = 1');
    assert_true($activeProvider !== $olderProvider, 'the active provider is not the oldest row');

    foreach ([
        'dashboard_widget_overdue',
        'dashboard_widget_upcoming',
        'dashboard_widget_ai',
        'dashboard_widget_monthly_budget',
        'dashboard_widget_period_budget',
        'dashboard_widget_payment_method_budget',
        'dashboard_widget_subscriptions',
        'dashboard_widget_savings',
        'dashboard_widget_category_cost',
        'dashboard_widget_layout',
    ] as $column) {
        assert_true($db->exec('ALTER TABLE settings DROP COLUMN ' . $column) !== false, 'can drop settings.' . $column);
    }
    assert_true($db->exec('ALTER TABLE payment_methods DROP COLUMN budget') !== false, 'can drop payment method budgets');
    wallos_test_forget_migrations($db, ['000079', '000080']);

    ob_start();
    require WALLOS_ROOT . '/includes/run_migrations.php';
    ob_end_clean();

    assert_same($activeProvider, (int) $db->querySingle('SELECT id FROM ai_settings WHERE user_id = 1 AND selected = 1'),
        'the already selected provider is not replaced by the oldest row');
    assert_same(0, (int) $db->querySingle('SELECT selected FROM ai_settings WHERE id = ' . $olderProvider),
        'the oldest provider stays inactive');
    assert_same(0, (int) $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'),
        'an upstream password flag is not cleared');
    assert_same('keep-token', $db->querySingle('SELECT ical_token FROM user WHERE id = 1'),
        'an upstream calendar token is not cleared');
    assert_same('2030-01-31', $db->querySingle('SELECT anchor_date FROM subscriptions WHERE id = 80'),
        'an upstream billing anchor is not replaced');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'ai_settings_selected_user'"),
        'the provider index is not duplicated');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_ical_token'"),
        'the calendar token index is not duplicated');
    assert_same(1, (int) $db->querySingle('SELECT dashboard_widget_overdue FROM settings LIMIT 1'),
        'a new widget flag defaults to visible');
    assert_same(1, (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('settings') WHERE name = 'dashboard_widget_layout'"),
        'layout column is added');
    assert_same(null, $db->querySingle('SELECT dashboard_widget_layout FROM settings LIMIT 1'),
        'a new layout is empty');
    assert_equals(0.0, (float) $db->querySingle('SELECT budget FROM payment_methods WHERE id = 1'),
        'a new payment method budget defaults to zero');
    assert_same(1, wallos_test_migration_count($db, '000071'), '000071 stays recorded and is not run again');
    assert_same(1, wallos_test_migration_count($db, '000073'), '000073 stays recorded and is not run again');
    assert_same(1, wallos_test_migration_count($db, '000079'), '000079 is recorded once');
    assert_same(1, wallos_test_migration_count($db, '000080'), '000080 is recorded once');

    $db->close();
});
