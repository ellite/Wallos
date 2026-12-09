<?php

// Monthly and yearly subscriptions billed late in the month need to remember
// which day that is: after a short month the next payment date no longer says.

$columns = [];
$result = $db->query('PRAGMA table_info(subscriptions)');
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $columns[] = $row['name'];
}

if (!in_array('anchor_date', $columns, true)) {
    $db->exec('ALTER TABLE subscriptions ADD COLUMN anchor_date TEXT');
}

// A next payment sitting on a month end stands in for a later start day when
// the two are a whole number of billing periods apart.
$db->exec("UPDATE subscriptions SET anchor_date = start_date
    WHERE anchor_date IS NULL AND cycle IN (3, 4) AND frequency > 0
      AND start_date < next_payment
      AND next_payment = date(next_payment, 'start of month', '+1 month', '-1 day')
      AND strftime('%d', start_date) > strftime('%d', next_payment)
      AND ((strftime('%Y', next_payment) - strftime('%Y', start_date)) * 12
           + strftime('%m', next_payment) - strftime('%m', start_date))
          % (frequency * CASE cycle WHEN 4 THEN 12 ELSE 1 END) = 0");

$db->exec('UPDATE subscriptions SET anchor_date = next_payment WHERE anchor_date IS NULL');
