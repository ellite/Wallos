<?php

// JSON layout for dashboard widget order and visibility (homepage Edit mode).
// Legacy per-widget boolean columns from 000079 remain as a read fallback.
//
// Earlier builds stored this column from migrations/000063.php, then from
// migrations/000070.php, then from migrations/000072.php, then from
// migrations/000074.php. Those filenames now belong to upstream, so this file
// is 000080. The column is added only when it is missing, which keeps a layout
// those builds already saved.

$layoutColumn = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('settings') WHERE name = 'dashboard_widget_layout'");
if ((int) $layoutColumn === 0) {
    $db->exec('ALTER TABLE settings ADD COLUMN dashboard_widget_layout TEXT DEFAULT NULL');
}
