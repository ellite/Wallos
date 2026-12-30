<?php
// Standalone as well as safe inside run_migrations.php's transaction.
// Do not depend on application includes: the migration test sandbox copies migrations only.
(function (SQLite3 $db): void {
    $previousExceptions = $db->enableExceptions(true);
    $db->exec('SAVEPOINT notify_days_json');
    try {
        $columns = [];
        $result = $db->query("PRAGMA table_info('subscriptions')");
        while ($column = $result->fetchArray(SQLITE3_ASSOC)) {
            $columns[$column['name']] = $column;
        }
        $result->finalize();
        if (!isset($columns['notify_days_before'])) {
            throw new RuntimeException('Missing subscriptions.notify_days_before');
        }
        $canonical = [];
        $result = $db->query('SELECT rowid AS notification_rowid, * FROM subscriptions');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $value = $row['notify_days_list'] ?? $row['notify_days_before'];
            // The pre-conversion notification helper treated legacy NULL as global.
            if ($value === null) $value = -1;
            if (!isset($row['notify_days_list']) && is_int($value) && $value >= -1) {
                $days = [$value];
            } elseif (!isset($row['notify_days_list']) && is_string($value) && preg_match('/^(?:-1|0|[1-9][0-9]*)$/D', $value) && (string)(int)$value === $value) {
                $days = [(int)$value];
            } else {
                $days = is_string($value) ? json_decode($value) : null;
                if (!is_array($days) || !$days || array_values($days) !== $days) {
                    throw new RuntimeException('Invalid notification days; migration aborted');
                }
                foreach ($days as $day) {
                    if (!is_int($day) || $day < -1 || (count($days) > 1 && $day > 180) || ($day === -1 && count($days) !== 1)) {
                        throw new RuntimeException('Invalid notification day; migration aborted');
                    }
                }
                if (count(array_unique($days)) !== count($days)) {
                    throw new RuntimeException('Duplicate notification days; migration aborted');
                }
                sort($days, SORT_NUMERIC);
            }
            $canonical[$row['notification_rowid']] = [json_encode($days, JSON_THROW_ON_ERROR), $row['notify_days_before']];
        }
        $result->finalize();
        $column = $columns['notify_days_before'];
        $correctSchema = strtoupper($column['type']) === 'TEXT' && (int)$column['notnull'] === 1
            && $column['dflt_value'] === "'[-1]'" && !isset($columns['notify_days_list']);
        $modern = version_compare(SQLite3::version()['versionString'], '3.35.0', '>=');
        $objects = [];
        if (!$correctSchema) {
            $result = $db->query("SELECT type, name, sql FROM sqlite_master WHERE tbl_name='subscriptions' AND type IN ('index','trigger') AND sql IS NOT NULL");
            while ($object = $result->fetchArray(SQLITE3_ASSOC)) $objects[] = $object;
            $result->finalize();
        }
        if (!$correctSchema && !$modern && $db->querySingle('PRAGMA foreign_keys')) {
            throw new RuntimeException('SQLite < 3.35 requires foreign_keys OFF before starting this migration');
        }
        foreach ($objects as $object) {
            $db->exec('DROP ' . strtoupper($object['type']) . ' "' . str_replace('"', '""', $object['name']) . '"');
        }
        if (!$correctSchema && $modern) {
            $db->exec('ALTER TABLE subscriptions RENAME COLUMN notify_days_before TO notify_days_before_legacy');
            $db->exec("ALTER TABLE subscriptions ADD COLUMN notify_days_before TEXT NOT NULL DEFAULT '[-1]'");
        }
        $stmt = $db->prepare('UPDATE subscriptions SET notify_days_before = :days WHERE rowid = :id');
        foreach ($canonical as $id => [$json, $original]) {
            if (($correctSchema || !$modern) && $json === $original) continue;
            $stmt->bindValue(':days', $json, SQLITE3_TEXT);
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $updated = $stmt->execute();
            $updated->finalize();
        }
        $stmt->close();
        if (!$correctSchema && $modern) {
            if (isset($columns['notify_days_list'])) $db->exec('ALTER TABLE subscriptions DROP COLUMN notify_days_list');
            $db->exec('ALTER TABLE subscriptions DROP COLUMN notify_days_before_legacy');
        } elseif (!$correctSchema) {
            // SQLite 3.16–3.34 lacks DROP COLUMN. Preserve table constraints,
            // indexes and triggers using the original CREATE SQL, not a fixed schema.
            // Foreign keys cannot be disabled inside the caller's transaction.
            $schema = $db->querySingle("SELECT sql FROM sqlite_master WHERE type='table' AND name='subscriptions'");
            // These two legacy columns are simple scalar definitions in both supported baselines.
            $identifier = '(?:"%s"|`%s`|\[%s\]|\b%s\b)';
            $before = sprintf($identifier, ...array_fill(0, 4, 'notify_days_before'));
            $list = sprintf($identifier, ...array_fill(0, 4, 'notify_days_list'));
            $schema = preg_replace('/' . $before . '\s+[^,)]*/i', "notify_days_before TEXT NOT NULL DEFAULT '[-1]'", $schema, 1, $replaced);
            if ($replaced !== 1) throw new RuntimeException('Cannot safely convert notification column definition');
            $schema = preg_replace('/,\s*' . $list . '\s+[^,)]*/i', '', $schema);
            $schema = preg_replace('/^(CREATE\s+TABLE\s+)(?:"subscriptions"|`subscriptions`|\[subscriptions\]|subscriptions)/i', '$1subscriptions_notify_days_new', $schema, 1, $replaced);
            if ($replaced !== 1) throw new RuntimeException('Cannot safely rebuild subscriptions');
            $db->exec($schema);
            $names = array_diff(array_keys($columns), ['notify_days_list']);
            $quoted = implode(',', array_map(fn($name) => '"' . str_replace('"', '""', $name) . '"', $names));
            $db->exec("INSERT INTO subscriptions_notify_days_new (rowid,$quoted) SELECT rowid,$quoted FROM subscriptions");
            $db->exec('DROP TABLE subscriptions');
            $db->exec('ALTER TABLE subscriptions_notify_days_new RENAME TO subscriptions');
        }
        foreach ($objects as $object) $db->exec($object['sql']);
        $db->exec('RELEASE SAVEPOINT notify_days_json');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK TO SAVEPOINT notify_days_json');
        $db->exec('RELEASE SAVEPOINT notify_days_json');
        throw $error;
    } finally {
        @$db->enableExceptions($previousExceptions);
    }
})($db);
