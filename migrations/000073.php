<?php

// The user table was created with a plain INTEGER PRIMARY KEY, so SQLite
// reuses the highest id once that account is deleted. Anything still keyed
// on the old id (a stale session, a leftover row) then belongs to the next
// account created. AUTOINCREMENT never hands an id out twice.
//
// SQLite cannot add AUTOINCREMENT in place, so the table is rebuilt from its
// own current definition (whatever columns earlier migrations added) with only
// the primary key clause changed. Copying the rows with their ids records the
// current maximum in sqlite_sequence. No table declares a foreign key to user.

$createSql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");

if (is_string($createSql) && stripos($createSql, 'AUTOINCREMENT') === false) {
    $newSql = preg_replace('/^\s*CREATE\s+TABLE\s+["`\[]?user["`\]]?\s*\(/i', 'CREATE TABLE user_autoincrement (', $createSql, 1, $renamed);
    $newSql = preg_replace('/\bid\s+INTEGER\s+PRIMARY\s+KEY\b/i', 'id INTEGER PRIMARY KEY AUTOINCREMENT', $newSql, 1, $keyed);

    if ($renamed !== 1 || $keyed !== 1) {
        throw new RuntimeException('Unexpected user table definition; cannot add AUTOINCREMENT.');
    }

    // Indexes and triggers are dropped with the table; recreate them after.
    $dependents = [];
    $result = $db->query("SELECT sql FROM sqlite_master WHERE tbl_name = 'user' AND type IN ('index', 'trigger') AND sql IS NOT NULL");
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $dependents[] = $row['sql'];
    }

    $db->exec($newSql);
    $db->exec('INSERT INTO user_autoincrement SELECT * FROM user');
    $db->exec('DROP TABLE user');
    $db->exec('ALTER TABLE user_autoincrement RENAME TO user');

    foreach ($dependents as $sql) {
        $db->exec($sql);
    }
}
