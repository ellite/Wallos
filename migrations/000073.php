<?php

// Dashboard widget visibility flags (default ON so existing dashboard layout is unchanged)
// and per-payment-method budget amounts for period-scoped method budget widgets.
//
// Upstream v5.13.0 owns 000071 (ai_settings.selected) and 000072
// (user.local_password_set). This file follows them. The layout column is 000074.
//
// The migration runner records filenames, not file contents, and upstream's
// runner aborts the whole migration when a statement throws. Installs that
// already applied this branch recorded migrations/000071.php and
// migrations/000072.php for the widget columns and the layout column, so the
// runner skips upstream's files of those names. The same happened earlier with
// migrations/000060.php–migrations/000063.php and with migrations/000069.php
// and migrations/000070.php.
//
// Re-apply those skipped files here. They only add missing tables and columns,
// or repair invalid frequencies. Do not require 000071.php or 000072.php:
// both use a bare ALTER TABLE / CREATE UNIQUE INDEX, which throws if this
// migration runs again on a database that already has the column or index
// (a fresh install, where 000071 and 000072 just ran, or an upstream install
// upgrading onto this branch). Apply the same statements only when the column
// or index is missing, and only backfill rows in that case so an existing
// provider selection or local-password flag is left alone.

require __DIR__ . '/000060.php';
require __DIR__ . '/000061.php';
require __DIR__ . '/000062.php';
require __DIR__ . '/000063.php';
require __DIR__ . '/000069.php';
require __DIR__ . '/000070.php';

$selectedColumn = $db->query("SELECT * FROM pragma_table_info('ai_settings') WHERE name='selected'");
if ($selectedColumn->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec("ALTER TABLE ai_settings ADD COLUMN selected INTEGER NOT NULL DEFAULT 0");
    $db->exec("UPDATE ai_settings SET selected = 1 WHERE id IN (SELECT MIN(id) FROM ai_settings GROUP BY user_id)");
}

$selectedIndex = $db->query("SELECT name FROM sqlite_master WHERE type='index' AND name='ai_settings_selected_user'");
if ($selectedIndex->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec("CREATE UNIQUE INDEX ai_settings_selected_user ON ai_settings(user_id) WHERE selected = 1");
}

$localPasswordColumn = $db->query("SELECT * FROM pragma_table_info('user') WHERE name='local_password_set'");
if ($localPasswordColumn->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec("ALTER TABLE user ADD COLUMN local_password_set INTEGER DEFAULT 1 CHECK (local_password_set IN (0, 1))");
    $db->exec("UPDATE user SET local_password_set = NULL WHERE oidc_sub IS NOT NULL AND oidc_sub != ''");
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
    $columnQuery = $db->query("SELECT * FROM pragma_table_info('settings') WHERE name='" . $column . "'");
    if ($columnQuery->fetchArray(SQLITE3_ASSOC) === false) {
        $db->exec("ALTER TABLE settings ADD COLUMN {$column} BOOLEAN DEFAULT 1");
        $db->exec("UPDATE settings SET {$column} = 1");
    }
}

$budgetColumn = $db->query("SELECT * FROM pragma_table_info('payment_methods') WHERE name='budget'");
if ($budgetColumn->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec('ALTER TABLE payment_methods ADD COLUMN budget REAL DEFAULT 0');
    $db->exec('UPDATE payment_methods SET budget = 0');
}

?>
