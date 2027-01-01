<?php

// A null layout keeps the default dashboard for existing and new accounts.
$columnQuery = $db->query("SELECT * FROM pragma_table_info('settings') WHERE name = 'dashboard_widget_layout'");
if ($columnQuery->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec('ALTER TABLE settings ADD COLUMN dashboard_widget_layout TEXT DEFAULT NULL');
}
