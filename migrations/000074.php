<?php

// The iCalendar export URL used to carry the account's API key, which also
// authenticates every write endpoint of the API. Calendar clients get their
// own token instead, one that only opens the read-only iCal feed. It is
// created the first time the calendar page is opened.

$columns = [];
$result = $db->query('PRAGMA table_info(user)');
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $columns[] = $row['name'];
}

if (!in_array('ical_token', $columns, true)) {
    $db->exec('ALTER TABLE user ADD COLUMN ical_token TEXT');
}

$db->exec('CREATE UNIQUE INDEX IF NOT EXISTS user_ical_token ON user (ical_token) WHERE ical_token IS NOT NULL');
