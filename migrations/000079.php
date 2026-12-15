<?php

// The day a free trial turns into a paid subscription. Empty for everything
// that is not, and was not, a trial.

$columns = [];
$result = $db->query('PRAGMA table_info(subscriptions)');
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $columns[] = $row['name'];
}

if (!in_array('trial_end_date', $columns, true)) {
    $db->exec('ALTER TABLE subscriptions ADD COLUMN trial_end_date TEXT');
}

?>
