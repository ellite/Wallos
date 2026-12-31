<?php

// This migration lets each user convert the prices on the dashboard to their
// main currency; it is off by default, so the dashboard stays as it was.

$columnQuery = $db->query("SELECT * FROM pragma_table_info('settings') WHERE name='convert_dashboard_prices'");
if ($columnQuery->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec('ALTER TABLE settings ADD COLUMN convert_dashboard_prices BOOLEAN DEFAULT 0');
    $db->exec('UPDATE settings SET convert_dashboard_prices = 0');
}
