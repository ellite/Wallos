<?php

// Dashboard widget visibility flags (default ON so the existing dashboard stays
// visible) and per-payment-method budget amounts.
//
// Upstream owns 000073 (user.id AUTOINCREMENT) through 000078 (one yearly-cost
// row per day). This file follows them. The layout column is 000080.
//
// The migration runner records filenames, not file contents, and rolls the
// whole file back when a statement throws. Installs of this branch already
// recorded migrations/000073.php and migrations/000074.php for the widget
// columns and the layout column, so the runner skips upstream's files of
// those names. The same happened earlier with migrations/000060.php through
// migrations/000063.php and with migrations/000069.php and migrations/000070.php.
//
// Re-apply every skipped change here, and re-apply 000075 through 000078 as
// well: a fresh install and an upstream install have already run them, and a
// branch install runs the new filenames first. Upstream's own ALTER TABLE and
// CREATE INDEX statements are not safe to execute twice, so each statement
// below is guarded with pragma_table_info or sqlite_master. Do not require
// 000071.php or 000072.php: both are a bare ALTER TABLE / CREATE UNIQUE INDEX.

require __DIR__ . '/000060.php';
require __DIR__ . '/000061.php';
require __DIR__ . '/000062.php';
require __DIR__ . '/000063.php';
require __DIR__ . '/000069.php';
require __DIR__ . '/000070.php';

// Those files leave a SQLite3Result open when the column or table they check
// is already there. SQLite then refuses the user-table rebuild below with
// "database table is locked". Drop the results before any further schema change.
unset($columnQuery, $tableQuery, $result);

$selectedColumn = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('ai_settings') WHERE name = 'selected'");
if ((int) $selectedColumn === 0) {
    $db->exec('ALTER TABLE ai_settings ADD COLUMN selected INTEGER NOT NULL DEFAULT 0');
    $db->exec('UPDATE ai_settings SET selected = 1 WHERE id IN (SELECT MIN(id) FROM ai_settings GROUP BY user_id)');
}

$selectedIndex = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'ai_settings_selected_user'");
if ((int) $selectedIndex === 0) {
    $db->exec('CREATE UNIQUE INDEX ai_settings_selected_user ON ai_settings(user_id) WHERE selected = 1');
}

$localPasswordColumn = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('user') WHERE name = 'local_password_set'");
if ((int) $localPasswordColumn === 0) {
    $db->exec('ALTER TABLE user ADD COLUMN local_password_set INTEGER DEFAULT 1 CHECK (local_password_set IN (0, 1))');
    $db->exec("UPDATE user SET local_password_set = NULL WHERE oidc_sub IS NOT NULL AND oidc_sub != ''");
}

// 000073. The upstream file rebuilds user only while sqlite_master still shows
// a primary key without AUTOINCREMENT, and throws if that definition is not
// the one it knows how to rewrite. Skip the require once the rebuild is done
// so a second run does not touch rows that are already safe.
$userSql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
if (!is_string($userSql) || stripos($userSql, 'AUTOINCREMENT') === false) {
    require __DIR__ . '/000073.php';
}

// 000074. Calendar clients get a token that cannot call the write API.
$icalColumn = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('user') WHERE name = 'ical_token'");
if ((int) $icalColumn === 0) {
    $db->exec('ALTER TABLE user ADD COLUMN ical_token TEXT');
}

$icalIndex = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'user_ical_token'");
if ((int) $icalIndex === 0) {
    $db->exec('CREATE UNIQUE INDEX user_ical_token ON user (ical_token) WHERE ical_token IS NOT NULL');
}

// 000075. Remember the billing day for monthly and yearly schedules. The
// backfill only fills rows that still have no anchor, so a date already stored
// is left alone.
$subscriptionColumns = [];
$subscriptionColumnQuery = $db->query("SELECT name FROM pragma_table_info('subscriptions')");
while ($subscriptionColumn = $subscriptionColumnQuery->fetchArray(SQLITE3_ASSOC)) {
    $subscriptionColumns[$subscriptionColumn['name']] = true;
}

if (!isset($subscriptionColumns['anchor_date'])) {
    $db->exec('ALTER TABLE subscriptions ADD COLUMN anchor_date TEXT');
    $subscriptionColumns['anchor_date'] = true;
}

if (isset(
    $subscriptionColumns['anchor_date'],
    $subscriptionColumns['start_date'],
    $subscriptionColumns['next_payment'],
    $subscriptionColumns['cycle'],
    $subscriptionColumns['frequency']
)) {
    $db->exec("UPDATE subscriptions SET anchor_date = start_date
        WHERE anchor_date IS NULL AND cycle IN (3, 4) AND frequency > 0
          AND start_date < next_payment
          AND next_payment = date(next_payment, 'start of month', '+1 month', '-1 day')
          AND strftime('%d', start_date) > strftime('%d', next_payment)
          AND ((strftime('%Y', next_payment) - strftime('%Y', start_date)) * 12
               + strftime('%m', next_payment) - strftime('%m', start_date))
              % (frequency * CASE cycle WHEN 4 THEN 12 ELSE 1 END) = 0");

    $db->exec('UPDATE subscriptions SET anchor_date = next_payment WHERE anchor_date IS NULL');
}

// 000076. One-time codes that hand a browser sign-in over to the mobile app.
$appSignInTable = $db->querySingle("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'app_sign_in_codes'");
if ($appSignInTable === null) {
    $db->exec('CREATE TABLE app_sign_in_codes (
        code_hash TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        challenge TEXT NOT NULL,
        expires_at INTEGER NOT NULL
    )');
}

// 000077. "No category" (the account's oldest category) was kept when another
// category was picked. Drop it only where another category is also selected,
// which makes a second run a no-op. Skip the statements when an earlier
// filename collision has not yet recreated the link table.
$canCleanCategories = $db->querySingle("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'subscription_categories'") !== null
    && $db->querySingle("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'categories'") !== null
    && (int) $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name = 'category_id'") === 1;

if ($canCleanCategories) {
    $db->exec('DELETE FROM subscription_categories
               WHERE category_id IN (SELECT MIN(id) FROM categories GROUP BY user_id)
                 AND subscription_id IN (SELECT subscription_id FROM subscription_categories
                                         GROUP BY subscription_id HAVING COUNT(*) > 1)');

    $db->exec('UPDATE subscriptions SET category_id = (
                   SELECT category_id FROM subscription_categories
                   WHERE subscription_id = subscriptions.id ORDER BY rowid LIMIT 1)
               WHERE category_id IN (SELECT MIN(id) FROM categories GROUP BY user_id)
                 AND id IN (SELECT subscription_id FROM subscription_categories)');
}

// 000078. Every scheduled job ran twice in the Docker image. Keep the later
// cost record of each day. A second run deletes nothing new.
$yearlyCostTable = $db->querySingle("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'total_yearly_cost'");
if ($yearlyCostTable !== null) {
    $db->exec('DELETE FROM total_yearly_cost WHERE rowid NOT IN (
                   SELECT MAX(rowid) FROM total_yearly_cost GROUP BY user_id, date)');
}

$widgetColumns = [
    'dashboard_widget_overdue',
    'dashboard_widget_upcoming',
    'dashboard_widget_ai',
    'dashboard_widget_monthly_budget',
    'dashboard_widget_period_budget',
    'dashboard_widget_payment_method_budget',
    'dashboard_widget_subscriptions',
    'dashboard_widget_savings',
    'dashboard_widget_category_cost',
];

foreach ($widgetColumns as $column) {
    $columnExists = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('settings') WHERE name = '" . $column . "'");
    if ((int) $columnExists === 0) {
        $db->exec("ALTER TABLE settings ADD COLUMN {$column} BOOLEAN DEFAULT 1");
        $db->exec("UPDATE settings SET {$column} = 1");
    }
}

$budgetColumn = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('payment_methods') WHERE name = 'budget'");
if ((int) $budgetColumn === 0) {
    $db->exec('ALTER TABLE payment_methods ADD COLUMN budget REAL DEFAULT 0');
    $db->exec('UPDATE payment_methods SET budget = 0');
}
